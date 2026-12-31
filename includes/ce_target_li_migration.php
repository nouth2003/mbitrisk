<?php

declare(strict_types=1);

/**
 * Phase 4 — Migrate Target Risk from stored L/I → planned CE controls (unified pipeline).
 */

require_once __DIR__ . '/ce_manual_target_to_ce.php';
require_once __DIR__ . '/ce_layered_3d_matrix.php';
require_once __DIR__ . '/ce_li_to_ce_migration.php';
require_once __DIR__ . '/ce_pipeline.php';

const CE_TARGET_LI_MIGRATION_PSEUDO_NAME = '[TGT] Migrated Target Control';
const CE_TARGET_LI_MIGRATION_PSEUDO_NUMBER = 'TGT-MIGRATED-001';
const CE_TARGET_LI_MIGRATION_SETTING_CONTROL_ID = 'ce_target_li_migration_pseudo_control_id';
const CE_TARGET_LI_MIGRATION_LOG = 'target_ce_migration.log';
const CE_TARGET_CONTROL_PREFIX_CUR = '[CUR] ';
const CE_TARGET_CONTROL_PREFIX_TGT = '[TGT] ';

/**
 * Discrete level → axis midpoint (Phase 4 reverse-snap spec).
 */
function ce_target_level_to_midpoint(int $level): float
{
    return match (max(1, min(5, $level))) {
        1 => 1.25,
        2 => 2.0,
        3 => 3.0,
        4 => 4.0,
        5 => 4.75,
        default => 3.0,
    };
}

/**
 * Derive target-axis CE from inherent L0 and target discrete level.
 * Uses midpoint formula first; falls back to binary-search snap if snap drifts.
 *
 * @return array{CE: float, method: string, snap_l: int, snap_i: int, warnings: array<int, string>}
 */
function ce_target_li_to_ce_compute(int $l0, int $i0, int $lt, int $it): array
{
    $warnings = [];
    $l0 = max(1, min(5, $l0));
    $i0 = max(1, min(5, $i0));
    $lt = max(1, min(5, $lt));
    $it = max(1, min(5, $it));

    $derive_axis = static function (int $inherent, int $target, string $axis) use (&$warnings): array {
        if ($target > $inherent) {
            $warnings[] = "{$axis}_target_gt_inherent";

            return ['ce' => 0.0, 'method' => 'invalid_gt_inherent', 'snap' => $target];
        }
        $mid = ce_target_level_to_midpoint($target);
        $ce_mid = max(0.0, min(1.0, 1.0 - ($mid / (float) max(1, $inherent))));
        $cont = (float) $inherent * (1.0 - $ce_mid);
        $snap = ce_snap_to_level($cont);
        if ($snap === $target) {
            return ['ce' => round($ce_mid, 6), 'method' => 'midpoint', 'snap' => $snap];
        }

        $ce_bs = ce_li_migration_derive_oce_axis((float) $inherent, $target);
        $cont_bs = (float) $inherent * (1.0 - $ce_bs);
        $snap_bs = ce_snap_to_level($cont_bs);
        if ($snap_bs !== $target) {
            $warnings[] = "{$axis}_snap_drift";
        }

        return ['ce' => round($ce_bs, 6), 'method' => 'binary_search', 'snap' => $snap_bs];
    };

    $l = $derive_axis($l0, $lt, 'L');
    $i = $derive_axis($i0, $it, 'I');

    return [
        'CE_L_target' => $l['ce'],
        'CE_I_target' => $i['ce'],
        'method_L' => $l['method'],
        'method_I' => $i['method'],
        'snap_L' => $l['snap'],
        'snap_I' => $i['snap'],
        'warnings' => $warnings,
        'score_li' => (float) ($lt * $it),
    ];
}

/**
 * Survival product Π(1 − eff) for one axis from control rows.
 */
function ce_target_li_axis_survival_product(array $controls, string $axis): float
{
    $product = 1.0;
    foreach ($controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $eff = $axis === 'impact'
            ? (float) ($row['effectiveness_impact'] ?? $row['ce_impact'] ?? 0)
            : (float) ($row['effectiveness_likelihood'] ?? $row['ce_likelihood'] ?? 0);
        $eff = max(0.0, min(1.0, $eff));
        $product *= (1.0 - $eff);
    }

    return max(0.0, min(1.0, $product));
}

/**
 * Binary-search planned incremental CE so merged current∪planned snaps to target discrete level.
 */
function ce_target_li_solve_planned_ce_for_snap(int $l0, int $target_discrete, float $current_survival_product): float
{
    $l0f = max(1.0, min(5.0, (float) $l0));
    $target = max(1, min(5, $target_discrete));
    $surv = max(0.0, min(1.0, $current_survival_product));

    if ($target >= (int) ceil($l0f - 1e-6)) {
        return 0.0;
    }

    $lo = 0.0;
    $hi = 1.0;
    for ($i = 0; $i < 64; $i++) {
        $mid = ($lo + $hi) / 2.0;
        $merged_surv = $surv * (1.0 - $mid);
        $ce_merged = 1.0 - $merged_surv;
        $cont = $l0f * (1.0 - $ce_merged);
        $snap = ce_snap_to_level($cont);
        if ($snap > $target) {
            $lo = $mid;
        } elseif ($snap < $target) {
            $hi = $mid;
        } else {
            return max(0.0, min(1.0, round($mid, 6)));
        }
    }

    return max(0.0, min(1.0, round(($lo + $hi) / 2.0, 6)));
}

/**
 * Incremental planned CE so merged current∪planned reaches target total CE on one axis.
 */
function ce_target_li_planned_incremental_ce(float $target_total_ce, float $current_survival_product): float
{
    $target_total_ce = max(0.0, min(1.0, $target_total_ce));
    $current_survival_product = max(0.0, min(1.0, $current_survival_product));
    if ($current_survival_product <= 1e-9) {
        return $target_total_ce;
    }
    $needed_survival = 1.0 - $target_total_ce;
    $planned_survival = $needed_survival / $current_survival_product;
    $planned_ce = 1.0 - $planned_survival;

    return max(0.0, min(1.0, round($planned_ce, 6)));
}

function ce_target_li_get_or_create_pseudo_control(): int
{
    if (function_exists('get_setting')) {
        $stored = (int) get_setting(CE_TARGET_LI_MIGRATION_SETTING_CONTROL_ID, '0');
        if ($stored > 0) {
            $db = db_open();
            $stmt = $db->prepare('SELECT id FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1');
            $stmt->bindValue(':id', $stored, PDO::PARAM_INT);
            $stmt->execute();
            $ok = (int) $stmt->fetchColumn();
            db_close($db);
            if ($ok > 0) {
                return $ok;
            }
        }
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT id FROM framework_controls WHERE control_number = :num AND deleted = 0 ORDER BY id ASC LIMIT 1'
    );
    $stmt->bindValue(':num', CE_TARGET_LI_MIGRATION_PSEUDO_NUMBER, PDO::PARAM_STR);
    $stmt->execute();
    $existing = (int) $stmt->fetchColumn();
    if ($existing > 0) {
        db_close($db);
        if (function_exists('update_or_insert_setting')) {
            update_or_insert_setting(CE_TARGET_LI_MIGRATION_SETTING_CONTROL_ID, (string) $existing);
        }

        return $existing;
    }

    $description = 'Auto-generated during Target L/I → planned CE migration (Phase 4 unified pipeline).';
    $cols = ['short_name', 'long_name', 'description', 'control_number', 'control_status', 'deleted'];
    $vals = [':short_name', ':long_name', ':description', ':control_number', '1', '0'];
    if (function_exists('field_exists_in_table') && field_exists_in_table('ce_design_percent', 'framework_controls')) {
        $cols[] = 'ce_design_percent';
        $vals[] = '0';
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('is_implicit', 'framework_controls')) {
        $cols[] = 'is_implicit';
        $vals[] = '1';
    }

    $sql = 'INSERT INTO framework_controls (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':short_name', CE_TARGET_LI_MIGRATION_PSEUDO_NAME, PDO::PARAM_STR);
    $stmt->bindValue(':long_name', CE_TARGET_LI_MIGRATION_PSEUDO_NAME, PDO::PARAM_STR);
    $stmt->bindValue(':description', $description, PDO::PARAM_STR);
    $stmt->bindValue(':control_number', CE_TARGET_LI_MIGRATION_PSEUDO_NUMBER, PDO::PARAM_STR);
    $stmt->execute();
    $control_id = (int) $db->lastInsertId();
    db_close($db);

    if ($control_id > 0 && function_exists('update_or_insert_setting')) {
        update_or_insert_setting(CE_TARGET_LI_MIGRATION_SETTING_CONTROL_ID, (string) $control_id);
    }

    return $control_id;
}

/**
 * @return array<string, mixed>|null
 */
function ce_target_li_load_risk_row(int $internal_risk_id): ?array
{
    if ($internal_risk_id <= 0 || !table_exists('risk_scoring')) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT rs.id, rs.CLASSIC_likelihood, rs.CLASSIC_impact,
               rs.target_likelihood, rs.target_impact, rs.target_risk,
               rs.current_risk, rs.ce_l_target, rs.ce_i_target, rs.ce_source,
               r.risk_code
        FROM risk_scoring rs
        LEFT JOIN risks r ON r.id = rs.id
        WHERE rs.id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: null;
}

/**
 * Audit one risk: compare L/I score vs CE pipeline target score.
 *
 * @return array<string, mixed>
 */
function ce_target_li_audit_risk(int $internal_risk_id): array
{
    $row = ce_target_li_load_risk_row($internal_risk_id);
    if ($row === null) {
        return ['risk_id' => $internal_risk_id, 'error' => 'not_found'];
    }

    $l0 = (int) ($row['CLASSIC_likelihood'] ?? 0);
    $i0 = (int) ($row['CLASSIC_impact'] ?? 0);
    $lt = (int) ($row['target_likelihood'] ?? 0);
    $it = (int) ($row['target_impact'] ?? 0);
    $stored_target = (float) ($row['target_risk'] ?? 0);

    $score_li = ($lt >= 1 && $it >= 1) ? (float) ($lt * $it) : null;
    $score_ce = null;
    $ce_source = (string) ($row['ce_source'] ?? '');

    if (function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
        $display = function_exists('get_display_risk_id') ? get_display_risk_id($internal_risk_id) : $internal_risk_id;
        $scores = get_risk_scores($display);
        if (is_array($scores)) {
            $score_ce = (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0);
        }
    }

    $controls = ce_load_control_effectiveness($internal_risk_id);
    $planned_count = count($controls['planned'] ?? []);

    return [
        'risk_id' => $internal_risk_id,
        'risk_code' => (string) ($row['risk_code'] ?? ''),
        'L0' => $l0,
        'I0' => $i0,
        'target_L' => $lt,
        'target_I' => $it,
        'score_li' => $score_li,
        'score_ce' => $score_ce,
        'stored_target' => $stored_target,
        'delta' => ($score_li !== null && $score_ce !== null) ? round($score_ce - $score_li, 4) : null,
        'ce_source' => $ce_source,
        'planned_controls' => $planned_count,
        'migrated_ce_L' => $row['ce_l_target'] ?? null,
        'migrated_ce_I' => $row['ce_i_target'] ?? null,
        'needs_migration' => $planned_count === 0
            && $lt >= 1 && $it >= 1
            && in_array($ce_source, ['', CE_MANUAL_TARGET_SOURCE_MIGRATED, 'migrated_manual'], true),
    ];
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_target_li_audit_all(array $options = []): array
{
    $limit = max(0, (int) ($options['limit'] ?? 0));
    $db = db_open();
    $sql = 'SELECT id FROM risks ORDER BY id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $ids = $db->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: [];
    db_close($db);

    $rows = [];
    $mismatches = [];
    foreach ($ids as $id) {
        $audit = ce_target_li_audit_risk((int) $id);
        $rows[] = $audit;
        $delta = $audit['delta'] ?? null;
        if ($delta !== null && abs((float) $delta) > 0.01) {
            $mismatches[] = $audit;
        }
    }

    return [
        'total' => count($rows),
        'mismatches' => $mismatches,
        'rows' => $rows,
    ];
}

/**
 * Bulk-apply [CUR]/[TGT] prefixes to all linked framework_controls.
 * Skips controls used as both current and planned (ambiguous shared name).
 *
 * @return array{updated: int, skipped_dual: int, skipped_prefixed: int}
 */
function ce_target_li_standardize_all_prefixes(): array
{
    $stats = ['updated' => 0, 'skipped_dual' => 0, 'skipped_prefixed' => 0];
    if (!table_exists('risk_control_effectiveness') || !table_exists('framework_controls')) {
        return $stats;
    }

    $db = db_open();
    $rows = $db->query("
        SELECT rce.control_id, GROUP_CONCAT(DISTINCT rce.status) AS statuses
        FROM risk_control_effectiveness rce
        JOIN framework_controls fc ON fc.id = rce.control_id AND fc.deleted = 0
        WHERE rce.control_id > 0
        GROUP BY rce.control_id
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    foreach ($rows as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $statuses = array_filter(array_map('trim', explode(',', (string) ($row['statuses'] ?? ''))));
        if (count($statuses) > 1) {
            $stats['skipped_dual']++;
            continue;
        }
        $status = $statuses[0] ?? '';
        if (!in_array($status, ['current', 'planned'], true)) {
            continue;
        }
        if (ce_target_li_standardize_control_prefix($cid, $status)) {
            $stats['updated']++;
        } else {
            $stats['skipped_prefixed']++;
        }
    }

    return $stats;
}

function ce_target_li_standardize_control_prefix(int $control_id, string $status): bool
{
    if ($control_id <= 0 || !table_exists('framework_controls')) {
        return false;
    }

    $prefix = $status === 'planned' ? CE_TARGET_CONTROL_PREFIX_TGT : CE_TARGET_CONTROL_PREFIX_CUR;
    $other = $status === 'planned' ? CE_TARGET_CONTROL_PREFIX_CUR : CE_TARGET_CONTROL_PREFIX_TGT;

    $db = db_open();
    $stmt = $db->prepare('SELECT short_name, long_name FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1');
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $fc = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$fc) {
        db_close($db);

        return false;
    }

    $short = (string) ($fc['short_name'] ?? '');
    $long = (string) ($fc['long_name'] ?? '');
    $changed = false;

    foreach (['short' => &$short, 'long' => &$long] as $key => &$name) {
        if (str_starts_with($name, $prefix) || str_starts_with($name, $other)) {
            continue;
        }
        $name = $prefix . ltrim($name);
        $changed = true;
    }
    unset($name);

    if (!$changed) {
        db_close($db);

        return false;
    }

    $upd = $db->prepare('UPDATE framework_controls SET short_name = :s, long_name = :l WHERE id = :id');
    $ok = $upd->execute([':s' => $short, ':l' => $long, ':id' => $control_id]);
    db_close($db);

    return (bool) $ok;
}

/**
 * Migrate one risk: L/I target → planned pseudo CE control.
 *
 * @return array<string, mixed>
 */
function ce_target_li_migrate_risk(int $internal_risk_id, int $pseudo_control_id, bool $dry_run = false): array
{
    $row = ce_target_li_load_risk_row($internal_risk_id);
    if ($row === null) {
        return ['ok' => false, 'risk_id' => $internal_risk_id, 'error' => 'not_found'];
    }

    $lt = (int) ($row['target_likelihood'] ?? 0);
    $it = (int) ($row['target_impact'] ?? 0);
    $l0 = (int) ($row['CLASSIC_likelihood'] ?? 0);
    $i0 = (int) ($row['CLASSIC_impact'] ?? 0);
    if ($lt < 1 || $it < 1 || $l0 < 1 || $i0 < 1) {
        return ['ok' => false, 'risk_id' => $internal_risk_id, 'error' => 'missing_target_li'];
    }

    $controls = ce_load_control_effectiveness($internal_risk_id);
    $pseudo_planned_id = null;
    foreach ($controls['planned'] ?? [] as $c) {
        if ((int) ($c['control_id'] ?? 0) === $pseudo_control_id) {
            $pseudo_planned_id = (int) ($c['id'] ?? 0);
            break;
        }
    }
    if (!empty($controls['planned']) && $pseudo_planned_id === null) {
        return ['ok' => false, 'risk_id' => $internal_risk_id, 'error' => 'already_has_planned', 'skipped' => true];
    }

    $before_score = (float) ($row['target_risk'] ?? ($lt * $it));
    if (function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
        $display = function_exists('get_display_risk_id') ? get_display_risk_id($internal_risk_id) : $internal_risk_id;
        $scores_before = get_risk_scores($display);
        if (is_array($scores_before)) {
            $before_score = (float) ($scores_before['target']['score_display'] ?? $scores_before['target']['score'] ?? $before_score);
        }
    }
    $computed = ce_target_li_to_ce_compute($l0, $i0, $lt, $it);
    $target_ce_l = (float) $computed['CE_L_target'];
    $target_ce_i = (float) $computed['CE_I_target'];

    $surv_l = ce_target_li_axis_survival_product($controls['current'] ?? [], 'likelihood');
    $surv_i = ce_target_li_axis_survival_product($controls['current'] ?? [], 'impact');
    $planned_l = ce_target_li_solve_planned_ce_for_snap($l0, $lt, $surv_l);
    $planned_i = ce_target_li_solve_planned_ce_for_snap($i0, $it, $surv_i);

    if ($dry_run) {
        return [
            'ok' => true,
            'risk_id' => $internal_risk_id,
            'dry_run' => true,
            'before_score' => $before_score,
            'target_ce_L' => $target_ce_l,
            'target_ce_I' => $target_ce_i,
            'planned_ce_L' => $planned_l,
            'planned_ce_I' => $planned_i,
            'computed' => $computed,
        ];
    }

    if (!function_exists('ce_upsert_control_effectiveness')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $seen = [];
    $upserted = ce_upsert_control_effectiveness(
        $internal_risk_id,
        $pseudo_control_id,
        $planned_l,
        $planned_i,
        'planned',
        $seen,
        null,
        null,
        'calculated',
        'calculated',
        'calculated',
        'Target L/I → planned CE migration (Phase 4)',
        'Target L/I → planned CE migration (Phase 4)'
    );
    if (!$upserted) {
        return ['ok' => false, 'risk_id' => $internal_risk_id, 'error' => 'upsert_failed'];
    }

    ce_target_li_standardize_control_prefix($pseudo_control_id, 'planned');
    foreach ($controls['current'] ?? [] as $c) {
        $cid = (int) ($c['control_id'] ?? 0);
        if ($cid > 0) {
            ce_target_li_standardize_control_prefix($cid, 'current');
        }
    }

    $db = db_open();
    $flags = 'target_li_to_ce_migrated';
    $upd = $db->prepare("
        UPDATE risk_scoring
           SET ce_source = :src,
               ce_pipeline_version = :ver,
               ce_migration_flags = :flags,
               ce_l_target = NULL,
               ce_i_target = NULL
         WHERE id = :id
    ");
    $upd->execute([
        ':src' => CE_MANUAL_TARGET_SOURCE_PLANNED,
        ':ver' => CE_MANUAL_TARGET_PIPELINE_VERSION,
        ':flags' => $flags,
        ':id' => $internal_risk_id,
    ]);
    db_close($db);

    $display = function_exists('get_display_risk_id') ? get_display_risk_id($internal_risk_id) : $internal_risk_id;
    if (function_exists('risk_scoring_is_v2') && risk_scoring_is_v2($internal_risk_id)) {
        require_once __DIR__ . '/ce_risk_scoring_v2.php';
        persist_risk_scores_v2($display);
    } elseif (function_exists('persist_risk_scores_from_ce_impl')) {
        persist_risk_scores_from_ce_impl($display);
    }

    $after_score = null;
    if (function_exists('get_risk_scores')) {
        $scores = get_risk_scores($display);
        if (is_array($scores)) {
            $after_score = (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0);
        }
    }

    return [
        'ok' => true,
        'risk_id' => $internal_risk_id,
        'before_score' => $before_score,
        'after_score' => $after_score,
        'delta' => ($after_score !== null) ? round($after_score - $before_score, 4) : null,
        'planned_ce_L' => $planned_l,
        'planned_ce_I' => $planned_i,
        'warnings' => $computed['warnings'] ?? [],
    ];
}

function ce_target_li_migration_log(string $line, ?string $log_path = null): void
{
    $path = $log_path ?? (dirname(__DIR__) . '/storage/logs/' . CE_TARGET_LI_MIGRATION_LOG);
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $ts = date('c');
    @file_put_contents($path, "[{$ts}] {$line}\n", FILE_APPEND);
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_target_li_migration_run(array $options = []): array
{
    $dry = !empty($options['dry_run']);
    $limit = max(0, (int) ($options['limit'] ?? 0));
    $only = max(0, (int) ($options['risk_id'] ?? 0));
    $log_path = (string) ($options['log_path'] ?? dirname(__DIR__) . '/storage/logs/' . CE_TARGET_LI_MIGRATION_LOG);

    $pseudo_id = ce_target_li_get_or_create_pseudo_control();
    if ($pseudo_id <= 0) {
        return ['ok' => false, 'error' => 'pseudo_control_create_failed'];
    }

    $db = db_open();
    if (!empty($options['force'])) {
        $sql = "
            SELECT rs.id
            FROM risk_scoring rs
            WHERE rs.target_likelihood IS NOT NULL
              AND rs.target_impact IS NOT NULL
              AND rs.target_likelihood >= 1
              AND rs.target_impact >= 1
        ";
    } else {
        $sql = "
            SELECT rs.id
            FROM risk_scoring rs
            WHERE rs.target_likelihood IS NOT NULL
              AND rs.target_impact IS NOT NULL
              AND rs.target_likelihood >= 1
              AND rs.target_impact >= 1
              AND (rs.ce_source IS NULL OR rs.ce_source IN ('migrated_manual', ''))
        ";
    }
    if ($only > 0) {
        $sql .= ' AND rs.id = ' . (int) $only;
    }
    $sql .= ' ORDER BY rs.id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $ids = $db->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: [];
    db_close($db);

    $stats = ['scanned' => 0, 'migrated' => 0, 'skipped' => 0, 'failed' => 0, 'drift' => []];
    $drift_report = [];

    foreach ($ids as $id) {
        $internal = (int) $id;
        $stats['scanned']++;
        $result = ce_target_li_migrate_risk($internal, $pseudo_id, $dry);
        if (!empty($result['skipped'])) {
            $stats['skipped']++;
            continue;
        }
        if (empty($result['ok'])) {
            $stats['failed']++;
            ce_target_li_migration_log("FAIL risk_id={$internal} " . ($result['error'] ?? 'unknown'), $log_path);
            continue;
        }

        $stats['migrated']++;
        $before = (float) ($result['before_score'] ?? 0);
        $after = (float) ($result['after_score'] ?? $before);
        $delta = round($after - $before, 4);
        $drift_report[] = [
            'risk_id' => $internal,
            'before_score' => $before,
            'after_score' => $after,
            'delta' => $delta,
        ];
        if (!$dry && abs($delta) > 0.01) {
            $stats['drift'][] = $internal;
        }
        ce_target_li_migration_log(
            sprintf(
                '%s risk_id=%d before=%.2f after=%.2f delta=%.4f planned_L=%.4f planned_I=%.4f',
                $dry ? 'DRY' : 'OK',
                $internal,
                $before,
                $after,
                $delta,
                (float) ($result['planned_ce_L'] ?? 0),
                (float) ($result['planned_ce_I'] ?? 0)
            ),
            $log_path
        );
    }

    if (!$dry && empty($stats['drift']) && function_exists('update_or_insert_setting')) {
        update_or_insert_setting(CE_TARGET_LI_MIGRATION_SETTING_COMPLETE, '1');
        $prefix_stats = ce_target_li_standardize_all_prefixes();
        ce_target_li_migration_log(
            'PREFIX bulk updated=' . (int) $prefix_stats['updated']
            . ' skipped_dual=' . (int) $prefix_stats['skipped_dual']
            . ' skipped_prefixed=' . (int) $prefix_stats['skipped_prefixed'],
            $log_path
        );
    }

    if (!$dry && function_exists('ce_recompute_all_dirty')) {
        require_once __DIR__ . '/ce_engine.php';
        ce_recompute_all_dirty();
    }

    return [
        'ok' => $stats['failed'] === 0,
        'dry_run' => $dry,
        'pseudo_control_id' => $pseudo_id,
        'stats' => $stats,
        'drift_report' => $drift_report,
        'log_path' => $log_path,
    ];
}
