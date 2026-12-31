<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Migrate manual Target Likelihood/Impact → stored Target CE (Phase 4 SSOT).
 *
 * Formula:
 *   CE_L_target = 1 − (L_t / L₀)
 *   CE_I_target = 1 − (I_t / I₀)
 *
 * Columns live on risk_scoring (scoring SSOT), not risks.
 */

const CE_MANUAL_TARGET_SOURCE_MIGRATED = 'migrated_manual';
const CE_MANUAL_TARGET_SOURCE_PLANNED = 'planned_controls';
const CE_MANUAL_TARGET_PIPELINE_VERSION = 'phase4_unified';
const CE_TARGET_LI_MIGRATION_SETTING_COMPLETE = 'target_li_ce_migration_complete';

/**
 * Phase 4 guard: block direct Target L/I in scoring when migration complete.
 */
function ce_target_li_scoring_guard_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }

    return get_setting(CE_TARGET_LI_MIGRATION_SETTING_COMPLETE, '0') === '1';
}

function ce_target_li_assert_scoring_not_li_direct(string $context = ''): void
{
    if (!ce_target_li_scoring_guard_enabled()) {
        return;
    }

    throw new LogicException(
        'Target L/I direct scoring is disabled after Phase 4 migration'
        . ($context !== '' ? " ({$context})" : '')
    );
}

/**
 * Ensure risk_scoring has Target CE storage columns.
 */
function ce_manual_target_to_ce_ensure_schema($db = null): bool
{
    $owned = false;
    if ($db === null) {
        $db = db_open();
        $owned = true;
    }
    try {
        if (!function_exists('table_exists') || !table_exists('risk_scoring')) {
            return false;
        }
        if (!field_exists_in_table('ce_l_target', 'risk_scoring')) {
            $db->exec('ALTER TABLE `risk_scoring` ADD COLUMN `ce_l_target` DECIMAL(8,6) NULL DEFAULT NULL');
        }
        if (!field_exists_in_table('ce_i_target', 'risk_scoring')) {
            $db->exec('ALTER TABLE `risk_scoring` ADD COLUMN `ce_i_target` DECIMAL(8,6) NULL DEFAULT NULL');
        }
        if (!field_exists_in_table('ce_source', 'risk_scoring')) {
            $db->exec(
                "ALTER TABLE `risk_scoring` ADD COLUMN `ce_source` VARCHAR(32) NULL DEFAULT NULL
                 COMMENT 'migrated_manual|planned_controls'"
            );
        }
        if (!field_exists_in_table('ce_pipeline_version', 'risk_scoring')) {
            $db->exec(
                "ALTER TABLE `risk_scoring` ADD COLUMN `ce_pipeline_version` VARCHAR(32) NULL DEFAULT NULL"
            );
        }
        if (!field_exists_in_table('ce_migration_flags', 'risk_scoring')) {
            $db->exec('ALTER TABLE `risk_scoring` ADD COLUMN `ce_migration_flags` VARCHAR(255) NULL DEFAULT NULL');
        }

        return true;
    } finally {
        if ($owned) {
            db_close($db);
        }
    }
}

/**
 * Core mapping: ordinal Target L/I + Inherent L₀/I₀ → Target CE fractions.
 *
 * @return array{
 *   CE_L_target: float,
 *   CE_I_target: float,
 *   warnings: array<int, string>,
 *   invalid_input: bool,
 *   L0: int,
 *   I0: int,
 *   Lt: int|null,
 *   It: int|null
 * }
 */
function ce_manual_target_to_ce_compute(
    int $L0,
    int $I0,
    $Lt,
    $It
): array {
    $warnings = [];
    $invalid = false;

    $L0 = (int) $L0;
    $I0 = (int) $I0;
    $lt_raw = ($Lt === null || $Lt === '') ? null : (int) $Lt;
    $it_raw = ($It === null || $It === '') ? null : (int) $It;

    $ce_l = 0.0;
    $ce_i = 0.0;

    if ($L0 <= 0) {
        $ce_l = 0.0;
        $warnings[] = 'L0_non_positive';
    } elseif ($lt_raw === null) {
        $ce_l = 0.0;
        $warnings[] = 'Lt_missing';
    } else {
        $lt = max(1, min(5, $lt_raw));
        if ($lt > $L0) {
            $ce_l = 0.0;
            $invalid = true;
            $warnings[] = 'Lt_gt_L0';
        } else {
            $ce_l = 1.0 - ($lt / $L0);
        }
    }

    if ($I0 <= 0) {
        $ce_i = 0.0;
        $warnings[] = 'I0_non_positive';
    } elseif ($it_raw === null) {
        $ce_i = 0.0;
        $warnings[] = 'It_missing';
    } else {
        $it = max(1, min(5, $it_raw));
        if ($it > $I0) {
            $ce_i = 0.0;
            $invalid = true;
            $warnings[] = 'It_gt_I0';
        } else {
            $ce_i = 1.0 - ($it / $I0);
        }
    }

    $ce_l = max(0.0, min(1.0, round($ce_l, 6)));
    $ce_i = max(0.0, min(1.0, round($ce_i, 6)));

    return [
        'CE_L_target' => $ce_l,
        'CE_I_target' => $ce_i,
        'warnings' => $warnings,
        'invalid_input' => $invalid,
        'L0' => $L0,
        'I0' => $I0,
        'Lt' => $lt_raw,
        'It' => $it_raw,
    ];
}

/**
 * @param array<string, mixed> $row risk_scoring row
 * @return array{ce_l: float, ce_i: float, source: string}|null
 */
function ce_manual_target_stored_ce_from_row(array $row): ?array
{
    if (!array_key_exists('ce_l_target', $row) && !array_key_exists('ce_i_target', $row)) {
        return null;
    }
    if ($row['ce_l_target'] === null && $row['ce_i_target'] === null) {
        return null;
    }
    $source = (string) ($row['ce_source'] ?? '');

    return [
        'ce_l' => max(0.0, min(1.0, (float) ($row['ce_l_target'] ?? 0))),
        'ce_i' => max(0.0, min(1.0, (float) ($row['ce_i_target'] ?? 0))),
        'source' => $source !== '' ? $source : CE_MANUAL_TARGET_SOURCE_MIGRATED,
    ];
}

/**
 * Resolve Target CE fractions for scoring.
 *
 * Priority: planned pipeline → stored migrated CE → mirror current CE.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $ce_stages compute_ce_pipeline_stages()
 * @return array{CE_L_target: float, CE_I_target: float, source: string, planned_count: int}
 */
function ce_resolve_target_ce_for_scoring(array $row, array $ce_stages, int $planned_count): array
{
    if (!function_exists('ce_target_baseline_from_row')) {
        require_once __DIR__ . '/ce_target_baseline.php';
    }
    $baseline = ce_target_baseline_from_row($row);
    if ($baseline !== null) {
        return [
            'CE_L_target' => (float) ($ce_stages['CE_L_target'] ?? 0),
            'CE_I_target' => (float) ($ce_stages['CE_I_target'] ?? 0),
            'source' => CE_TARGET_BASELINE_SOURCE,
            'planned_count' => $planned_count,
            'CE_baseline_L' => (float) $baseline['CE_L'],
            'CE_baseline_I' => (float) $baseline['CE_I'],
        ];
    }

    if ($planned_count > 0) {
        return [
            'CE_L_target' => (float) ($ce_stages['CE_L_target'] ?? 0),
            'CE_I_target' => (float) ($ce_stages['CE_I_target'] ?? 0),
            'source' => CE_MANUAL_TARGET_SOURCE_PLANNED,
            'planned_count' => $planned_count,
        ];
    }

    $stored = ce_manual_target_stored_ce_from_row($row);
    if ($stored !== null && $stored['source'] === CE_MANUAL_TARGET_SOURCE_MIGRATED) {
        if (function_exists('ce_target_li_scoring_guard_enabled') && ce_target_li_scoring_guard_enabled()) {
            // Phase 4 complete: migrated_manual row CE is legacy; planned controls are SSOT.
            return [
                'CE_L_target' => (float) ($ce_stages['CE_L_target'] ?? $ce_stages['CE_L_current'] ?? 0),
                'CE_I_target' => (float) ($ce_stages['CE_I_target'] ?? $ce_stages['CE_I_current'] ?? 0),
                'source' => $planned_count > 0 ? CE_MANUAL_TARGET_SOURCE_PLANNED : 'mirrors_current_no_planned',
                'planned_count' => $planned_count,
            ];
        }

        return [
            'CE_L_target' => $stored['ce_l'],
            'CE_I_target' => $stored['ce_i'],
            'source' => CE_MANUAL_TARGET_SOURCE_MIGRATED,
            'planned_count' => 0,
        ];
    }

    return [
        'CE_L_target' => (float) ($ce_stages['CE_L_current'] ?? $ce_stages['CE_L_target'] ?? 0),
        'CE_I_target' => (float) ($ce_stages['CE_I_current'] ?? $ce_stages['CE_I_target'] ?? 0),
        'source' => 'mirrors_current_no_planned',
        'planned_count' => 0,
    ];
}

/**
 * @param resource|PDO $logfh
 */
function ce_manual_target_to_ce_log_line($logfh, string $line): void
{
    $ts = date('c');
    $out = "[{$ts}] {$line}\n";
    if (is_resource($logfh)) {
        fwrite($logfh, $out);
    }
    if (php_sapi_name() === 'cli') {
        fwrite(STDOUT, $out);
    }
}

/**
 * @param array{dry_run?: bool, force?: bool, limit?: int, log_path?: string} $options
 * @return array<string, mixed>
 */
function ce_manual_target_to_ce_run(array $options = []): array
{
    $dry = !empty($options['dry_run']);
    $force = !empty($options['force']) || !empty($options['force_recompute']);
    $limit = max(0, (int) ($options['limit'] ?? 0));
    $log_path = (string) ($options['log_path'] ?? (dirname(__DIR__) . '/logs/ce_migration.log'));

    $log_dir = dirname($log_path);
    if (!is_dir($log_dir)) {
        @mkdir($log_dir, 0775, true);
    }
    $logfh = @fopen($log_path, 'ab');
    if ($logfh === false) {
        $logfh = fopen('php://temp', 'wb');
    }

    ce_manual_target_to_ce_ensure_schema();

    $db = db_open();
    $stats = [
        'scanned' => 0,
        'migrated' => 0,
        'skipped' => 0,
        'warnings' => 0,
        'invalid' => 0,
        'errors' => 0,
        'dry_run' => $dry,
        'force' => $force,
    ];

    $sql = '
        SELECT id,
               CLASSIC_likelihood,
               CLASSIC_impact,
               target_likelihood,
               target_impact,
               manual_override_target,
               ce_l_target,
               ce_i_target,
               ce_source
        FROM risk_scoring
        WHERE (
                COALESCE(manual_override_target, 0) = 1
                OR target_likelihood IS NOT NULL
                OR target_impact IS NOT NULL
              )
        ORDER BY id ASC
    ';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int) $limit;
    }

    try {
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        ce_manual_target_to_ce_log_line($logfh, 'ERROR query: ' . $e->getMessage());
        db_close($db);
        if (is_resource($logfh)) {
            fclose($logfh);
        }

        return ['ok' => false, 'stats' => $stats, 'error' => $e->getMessage()];
    }

    $upd = $db->prepare('
        UPDATE risk_scoring
           SET ce_l_target = :ce_l,
               ce_i_target = :ce_i,
               ce_source = :src,
               ce_pipeline_version = :ver,
               ce_migration_flags = :flags,
               manual_override_target = 0
         WHERE id = :id
    ');

    foreach ($rows as $row) {
        $stats['scanned']++;
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }

        $has_stored = ($row['ce_l_target'] !== null && $row['ce_l_target'] !== '')
            || ($row['ce_i_target'] !== null && $row['ce_i_target'] !== '');
        if ($has_stored && !$force) {
            $stats['skipped']++;
            ce_manual_target_to_ce_log_line($logfh, "SKIP risk_id={$id} already has Target CE (use --force-recompute)");
            continue;
        }

        $L0 = (int) ($row['CLASSIC_likelihood'] ?? 0);
        $I0 = (int) ($row['CLASSIC_impact'] ?? 0);
        $Lt = $row['target_likelihood'] ?? null;
        $It = $row['target_impact'] ?? null;

        // If only override flag with empty target L/I, nothing to migrate.
        if (($Lt === null || $Lt === '') && ($It === null || $It === '')) {
            $stats['skipped']++;
            ce_manual_target_to_ce_log_line($logfh, "SKIP risk_id={$id} no target_L/I values");
            continue;
        }

        $computed = ce_manual_target_to_ce_compute($L0, $I0, $Lt, $It);
        if ($computed['warnings'] !== []) {
            $stats['warnings']++;
        }
        if ($computed['invalid_input']) {
            $stats['invalid']++;
        }

        $flags = $computed['invalid_input'] ? 'invalid_input' : null;
        if ($computed['warnings'] !== []) {
            $flags = trim(($flags ? $flags . ',' : '') . implode(',', $computed['warnings']), ',');
        }

        $line = sprintf(
            'risk_id=%d L0=%d Lt=%s I0=%d It=%s → CE_L=%.6f CE_I=%.6f warnings=%s invalid=%s',
            $id,
            $computed['L0'],
            $computed['Lt'] === null ? 'null' : (string) $computed['Lt'],
            $computed['I0'],
            $computed['It'] === null ? 'null' : (string) $computed['It'],
            $computed['CE_L_target'],
            $computed['CE_I_target'],
            $computed['warnings'] === [] ? '-' : implode('|', $computed['warnings']),
            $computed['invalid_input'] ? '1' : '0'
        );
        ce_manual_target_to_ce_log_line($logfh, ($dry ? 'DRY ' : 'MIGRATE ') . $line);

        if ($dry) {
            $stats['migrated']++;
            continue;
        }

        try {
            $upd->execute([
                ':ce_l' => $computed['CE_L_target'],
                ':ce_i' => $computed['CE_I_target'],
                ':src' => CE_MANUAL_TARGET_SOURCE_MIGRATED,
                ':ver' => CE_MANUAL_TARGET_PIPELINE_VERSION,
                ':flags' => $flags,
                ':id' => $id,
            ]);
            $stats['migrated']++;

            if (function_exists('risk_score_cache_clear_meta')) {
                require_once __DIR__ . '/risk_score_cache.php';
                risk_score_cache_clear_meta($id);
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            ce_manual_target_to_ce_log_line($logfh, "ERROR risk_id={$id}: " . $e->getMessage());
        }
    }

    db_close($db);
    if (is_resource($logfh)) {
        fclose($logfh);
    }

    return [
        'ok' => $stats['errors'] === 0,
        'stats' => $stats,
        'log_path' => $log_path,
    ];
}

/**
 * Hard-disable new manual Target L/I overrides (Phase 4).
 */
function ce_manual_target_li_writes_disabled(): bool
{
    if (!empty($GLOBALS['ce_allow_legacy_manual_target_li'])) {
        return false;
    }
    if (function_exists('get_setting')) {
        $flag = get_setting('ce_manual_target_li_enabled');
        if ($flag === '1' || $flag === 1 || $flag === true || $flag === 'true') {
            return false;
        }
    }

    // Default: disabled after Phase 4 hardening.
    return true;
}

/**
 * Whether a stored manual Target L/I override is currently authoritative.
 *
 * Phase 4 scoring already ignores manual Target L/I when writes are disabled,
 * so the legacy flag must not keep freezing persisted Target Risk away from CE.
 *
 * @param array<string, mixed> $row
 */
function ce_manual_target_override_is_effective(array $row): bool
{
    if (empty($row['manual_override_target'])) {
        return false;
    }

    return !ce_manual_target_li_writes_disabled();
}
