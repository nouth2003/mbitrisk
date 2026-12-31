<?php

declare(strict_types=1);

/**
 * Phase 5 — Normalize controls, remove synthetic artifacts, validate zero drift.
 */

require_once __DIR__ . '/ce_target_baseline.php';
require_once __DIR__ . '/ce_target_li_migration.php';
require_once __DIR__ . '/ce_pipeline.php';

const CE_PHASE5_LOG = 'phase5_cleanup.log';

function ce_phase5_log(string $line, ?string $log_path = null): void
{
    $path = $log_path ?? (dirname(__DIR__) . '/storage/logs/' . CE_PHASE5_LOG);
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $ts = date('c');
    @file_put_contents($path, "[{$ts}] {$line}\n", FILE_APPEND);
}

function ce_phase5_ensure_prefix(string $name, string $prefix): string
{
    if (str_starts_with($name, $prefix)) {
        return $name;
    }
    $other = $prefix === CE_TARGET_CONTROL_PREFIX_CUR
        ? CE_TARGET_CONTROL_PREFIX_TGT
        : CE_TARGET_CONTROL_PREFIX_CUR;
    if (str_starts_with($name, $other)) {
        return $prefix . ltrim(substr($name, strlen($other)));
    }

    return $prefix . ltrim($name);
}

function ce_phase5_cleanup_orphan_rce_rows(bool $dry_run = false): int
{
    if (!table_exists('risk_control_effectiveness') || !table_exists('framework_controls')) {
        return 0;
    }
    $db = db_open();
    if ($dry_run) {
        $count = (int) $db->query("
            SELECT COUNT(*) FROM risk_control_effectiveness rce
            LEFT JOIN framework_controls fc ON fc.id = rce.control_id AND fc.deleted = 0
            WHERE fc.id IS NULL
        ")->fetchColumn();
        db_close($db);

        return $count;
    }
    $del = $db->exec("
        DELETE rce FROM risk_control_effectiveness rce
        LEFT JOIN framework_controls fc ON fc.id = rce.control_id AND fc.deleted = 0
        WHERE fc.id IS NULL
    ");
    db_close($db);

    return (int) $del;
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_phase5_split_dual_status_controls(array $options = []): array
{
    $dry = !empty($options['dry_run']);
    $log_path = (string) ($options['log_path'] ?? dirname(__DIR__) . '/storage/logs/' . CE_PHASE5_LOG);
    $stats = ['scanned' => 0, 'split' => 0, 'failed' => 0, 'rows' => []];

    if (!table_exists('risk_control_effectiveness') || !table_exists('framework_controls')) {
        return ['ok' => false, 'error' => 'missing_tables', 'stats' => $stats];
    }

    $db = db_open();
    $dual = $db->query("
        SELECT rce.control_id, COUNT(DISTINCT rce.status) AS status_cnt, COUNT(DISTINCT rce.risk_id) AS risk_count
        FROM risk_control_effectiveness rce
        INNER JOIN framework_controls fc ON fc.id = rce.control_id AND fc.deleted = 0
        GROUP BY rce.control_id
        HAVING COUNT(DISTINCT rce.status) > 1
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    foreach ($dual as $entry) {
        $stats['scanned']++;
        $orig_id = (int) ($entry['control_id'] ?? 0);
        if ($orig_id <= 0) {
            continue;
        }

        $db = db_open();
        $stmt = $db->prepare('SELECT * FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1');
        $stmt->bindValue(':id', $orig_id, PDO::PARAM_INT);
        $stmt->execute();
        $fc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$fc) {
            $stats['failed']++;
            db_close($db);
            ce_phase5_log("SPLIT_FAIL missing framework_control id={$orig_id}", $log_path);
            continue;
        }

        $short = ce_phase5_ensure_prefix((string) ($fc['short_name'] ?? ''), CE_TARGET_CONTROL_PREFIX_CUR);
        $long = ce_phase5_ensure_prefix((string) ($fc['long_name'] ?? $fc['short_name'] ?? ''), CE_TARGET_CONTROL_PREFIX_CUR);
        $clone_short = ce_phase5_ensure_prefix((string) ($fc['short_name'] ?? ''), CE_TARGET_CONTROL_PREFIX_TGT);
        $clone_long = ce_phase5_ensure_prefix((string) ($fc['long_name'] ?? $fc['short_name'] ?? ''), CE_TARGET_CONTROL_PREFIX_TGT);
        $clone_number = trim((string) ($fc['control_number'] ?? ''));
        if ($clone_number === '') {
            $clone_number = 'CTRL-' . $orig_id;
        }
        $clone_number .= '-TGT-' . $orig_id;

        if ($dry) {
            db_close($db);
            $stats['split']++;
            $stats['rows'][] = [
                'old_id' => $orig_id,
                'new_id' => null,
                'affected_risks' => (int) ($entry['risk_count'] ?? 0),
                'dry_run' => true,
            ];
            continue;
        }

        try {
            $db->beginTransaction();

            $upd = $db->prepare('UPDATE framework_controls SET short_name = :s, long_name = :l WHERE id = :id');
            $upd->execute([':s' => $short, ':l' => $long, ':id' => $orig_id]);

            unset($fc['id']);
            $fc['short_name'] = $clone_short;
            $fc['long_name'] = $clone_long;
            $fc['control_number'] = $clone_number;

            $cols = array_keys($fc);
            $placeholders = array_map(static fn ($c) => ':' . $c, $cols);
            $ins = $db->prepare(
                'INSERT INTO framework_controls (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')'
            );
            foreach ($fc as $col => $val) {
                $ins->bindValue(':' . $col, $val);
            }
            $ins->execute();
            $clone_id = (int) $db->lastInsertId();

            $remap = $db->prepare("
                UPDATE risk_control_effectiveness
                   SET control_id = :clone
                 WHERE control_id = :orig
                   AND status = 'planned'
            ");
            $remap->execute([':clone' => $clone_id, ':orig' => $orig_id]);
            $affected = $remap->rowCount();

            $db->commit();
            db_close($db);

            $stats['split']++;
            $stats['rows'][] = [
                'old_id' => $orig_id,
                'new_id' => $clone_id,
                'affected_risks' => $affected,
            ];
            ce_phase5_log("SPLIT old_id={$orig_id} new_id={$clone_id} affected={$affected}", $log_path);
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            db_close($db);
            $stats['failed']++;
            ce_phase5_log("SPLIT_FAIL id={$orig_id} " . $e->getMessage(), $log_path);
        }
    }

    return ['ok' => $stats['failed'] === 0, 'dry_run' => $dry, 'stats' => $stats];
}

/**
 * Snapshot target scores for drift validation.
 *
 * @param array<int, int> $risk_ids
 * @return array<int, float>
 */
function ce_phase5_snapshot_target_scores(array $risk_ids): array
{
    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    $out = [];
    foreach ($risk_ids as $id) {
        $internal = (int) $id;
        $display = function_exists('get_display_risk_id') ? get_display_risk_id($internal) : $internal;
        $scores = get_risk_scores($display);
        if (!is_array($scores)) {
            continue;
        }
        $out[$internal] = (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0);
    }

    return $out;
}

/**
 * Extract pipeline target CE and store as baseline; remove synthetic rce rows.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_phase5_migrate_synthetic_to_baseline(array $options = []): array
{
    $dry = !empty($options['dry_run']);
    $log_path = (string) ($options['log_path'] ?? dirname(__DIR__) . '/storage/logs/' . CE_PHASE5_LOG);
    $stats = ['scanned' => 0, 'migrated' => 0, 'skipped' => 0, 'failed' => 0, 'removed_links' => 0];

    ce_target_baseline_ensure_schema();

    $synthetic_ids = ce_target_baseline_get_synthetic_control_ids();
    if ($synthetic_ids === []) {
        return ['ok' => true, 'stats' => $stats, 'message' => 'no_synthetic_controls'];
    }

    $in = implode(',', array_map('intval', $synthetic_ids));
    $db = db_open();
    $risk_ids = $db->query(
        "SELECT DISTINCT risk_id FROM risk_control_effectiveness WHERE control_id IN ({$in})"
    )->fetchAll(PDO::FETCH_COLUMN) ?: [];
    db_close($db);

    foreach ($risk_ids as $rid) {
        $internal = (int) $rid;
        $stats['scanned']++;

        $controls = ce_load_control_effectiveness($internal);
        $current = $controls['current'] ?? [];
        $all_planned = $controls['planned'] ?? [];
        $real_planned = ce_target_baseline_filter_controls($all_planned);

        $stages = compute_ce_pipeline_stages($current, $all_planned);
        $baseline_l = (float) ($stages['CE_L_target'] ?? 0);
        $baseline_i = (float) ($stages['CE_I_target'] ?? 0);

        if ($dry) {
            $stats['migrated']++;
            continue;
        }

        $db = db_open();
        try {
            $db->beginTransaction();

            $upd = $db->prepare("
                UPDATE risk_scoring
                   SET target_ce_baseline_l = :bl,
                       target_ce_baseline_i = :bi,
                       ce_source = :src,
                       ce_pipeline_version = :ver,
                       ce_migration_flags = CONCAT(COALESCE(ce_migration_flags, ''), ',phase5_baseline')
                 WHERE id = :id
            ");
            $upd->execute([
                ':bl' => round($baseline_l, 6),
                ':bi' => round($baseline_i, 6),
                ':src' => CE_TARGET_BASELINE_SOURCE,
                ':ver' => CE_PIPELINE_VERSION,
                ':id' => $internal,
            ]);

            if (table_exists('risks')) {
                $rupd = $db->prepare('UPDATE risks SET target_li_deprecated = 1 WHERE id = :id');
                $rupd->execute([':id' => $internal]);
            }

            $del = $db->prepare(
                "DELETE FROM risk_control_effectiveness WHERE risk_id = :rid AND control_id IN ({$in})"
            );
            $del->execute([':rid' => $internal]);
            $removed = $del->rowCount();
            $stats['removed_links'] += $removed;

            $db->commit();
            db_close($db);

            $display = function_exists('get_display_risk_id') ? get_display_risk_id($internal) : $internal;
            if (function_exists('risk_scoring_is_v2') && risk_scoring_is_v2($internal)) {
                require_once __DIR__ . '/ce_risk_scoring_v2.php';
                persist_risk_scores_v2($display);
            } elseif (function_exists('persist_risk_scores_from_ce_impl')) {
                persist_risk_scores_from_ce_impl($display);
            }

            $stats['migrated']++;
            ce_phase5_log(
                sprintf(
                    'BASELINE risk_id=%d CE_L=%.4f CE_I=%.4f removed_links=%d real_planned=%d',
                    $internal,
                    $baseline_l,
                    $baseline_i,
                    $removed,
                    count($real_planned)
                ),
                $log_path
            );
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            db_close($db);
            $stats['failed']++;
            ce_phase5_log("BASELINE_FAIL risk_id={$internal} " . $e->getMessage(), $log_path);
        }
    }

    if (!$dry && $stats['failed'] === 0 && function_exists('update_or_insert_setting')) {
        update_or_insert_setting(CE_TARGET_PHASE5_SETTING_COMPLETE, '1');
    }

    if (!$dry && $synthetic_ids !== []) {
        $db = db_open();
        $in = implode(',', array_map('intval', $synthetic_ids));
        $db->exec("UPDATE framework_controls SET deleted = 1 WHERE id IN ({$in})");
        db_close($db);
        ce_phase5_log('SYNTHETIC_FRAMEWORK soft-deleted ids=' . $in, $log_path);
    }

    return ['ok' => $stats['failed'] === 0, 'dry_run' => $dry, 'stats' => $stats, 'synthetic_ids' => $synthetic_ids];
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_phase5_validate(array $options = []): array
{
    $before = (array) ($options['before_scores'] ?? []);
    $tolerance = (float) ($options['tolerance'] ?? 0.01);
    $drift = [];
    $checks = [
        'dual_status' => 0,
        'synthetic_links' => 0,
        'unprefixed' => 0,
        'baseline_risks' => 0,
    ];

    $db = db_open();
    $checks['dual_status'] = (int) $db->query("
        SELECT COUNT(*) FROM (
            SELECT rce.control_id
            FROM risk_control_effectiveness rce
            INNER JOIN framework_controls fc ON fc.id = rce.control_id AND fc.deleted = 0
            GROUP BY rce.control_id
            HAVING COUNT(DISTINCT rce.status) > 1
        ) t
    ")->fetchColumn();

    $synthetic_ids = ce_target_baseline_get_synthetic_control_ids();
    if ($synthetic_ids !== []) {
        $in = implode(',', array_map('intval', $synthetic_ids));
        $checks['synthetic_links'] = (int) $db->query(
            "SELECT COUNT(*) FROM risk_control_effectiveness WHERE control_id IN ({$in})"
        )->fetchColumn();
    }

    $checks['unprefixed'] = (int) $db->query("
        SELECT COUNT(DISTINCT fc.id)
        FROM framework_controls fc
        JOIN risk_control_effectiveness rce ON rce.control_id = fc.id
        WHERE fc.deleted = 0
          AND fc.short_name NOT LIKE '[CUR]%'
          AND fc.short_name NOT LIKE '[TGT]%'
    ")->fetchColumn();

    $checks['baseline_risks'] = (int) $db->query(
        "SELECT COUNT(*) FROM risk_scoring WHERE target_ce_baseline_l IS NOT NULL OR target_ce_baseline_i IS NOT NULL"
    )->fetchColumn();
    db_close($db);

    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    foreach ($before as $risk_id => $score_before) {
        $internal = (int) $risk_id;
        $display = function_exists('get_display_risk_id') ? get_display_risk_id($internal) : $internal;
        $scores = get_risk_scores($display);
        if (!is_array($scores)) {
            continue;
        }
        $score_after = (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0);
        $delta = round($score_after - (float) $score_before, 4);
        if (abs($delta) > $tolerance) {
            $drift[] = [
                'risk_id' => $internal,
                'before_score' => (float) $score_before,
                'after_score' => $score_after,
                'delta' => $delta,
            ];
        }
    }

    return [
        'ok' => $drift === [] && $checks['dual_status'] === 0 && $checks['synthetic_links'] === 0,
        'drift' => $drift,
        'checks' => $checks,
    ];
}

/**
 * Write markdown validation report.
 */
function ce_phase5_write_report(array $validation, array $options, string $report_path): void
{
    $lines = [];
    $lines[] = '# Phase 5 Validation Report';
    $lines[] = '';
    $lines[] = 'Generated: ' . date('c');
    $lines[] = '';
    $lines[] = '## Checks';
    $lines[] = '';
    foreach ($validation['checks'] ?? [] as $k => $v) {
        $lines[] = '- **' . $k . '**: ' . (int) $v;
    }
    $lines[] = '';
    $lines[] = '## Drift (|delta| > ' . ($options['tolerance'] ?? 0.01) . ')';
    $lines[] = '';
    $drift = $validation['drift'] ?? [];
    if ($drift === []) {
        $lines[] = '_None — zero drift._';
    } else {
        $lines[] = '| risk_id | before | after | delta |';
        $lines[] = '|--------:|-------:|------:|------:|';
        foreach ($drift as $row) {
            $lines[] = sprintf(
                '| %d | %.2f | %.2f | %.4f |',
                (int) $row['risk_id'],
                (float) $row['before_score'],
                (float) $row['after_score'],
                (float) $row['delta']
            );
        }
    }
    $lines[] = '';
    $lines[] = '## Success';
    $lines[] = '';
    $lines[] = $validation['ok'] ? '**PASS**' : '**FAIL**';

    $dir = dirname($report_path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    file_put_contents($report_path, implode("\n", $lines) . "\n");
}
