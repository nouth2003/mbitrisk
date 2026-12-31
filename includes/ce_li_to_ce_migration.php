<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * L/I BASE → CE BASE migration (Option A: single global pseudo control, DE=0, derived OCE).
 *
 * Preserves stored current L/I and risk score by deriving OCE from inherent vs current levels,
 * then validating via get_risk_scores() after migration.
 */

require_once realpath(__DIR__ . '/risk_id_helper.php');
require_once realpath(__DIR__ . '/ce_layered_3d_matrix.php');
require_once realpath(__DIR__ . '/ce_risk_scoring.php');

const CE_LI_MIGRATION_PSEUDO_NAME = 'Migrated Control (Auto)';
const CE_LI_MIGRATION_PSEUDO_NUMBER = 'MIGRATED-AUTO-001';
const CE_LI_MIGRATION_SETTING_CONTROL_ID = 'ce_li_migration_pseudo_control_id';
const CE_LI_MIGRATION_SETTING_COMPLETE = 'ce_li_to_ce_migration_complete';
const CE_LI_MIGRATION_EPS = 1e-6;

function ce_li_migration_schema_ready(): bool
{
    return function_exists('field_exists_in_table')
        && field_exists_in_table('ce_migrated', 'risk_scoring')
        && table_exists('risk_control_effectiveness')
        && table_exists('framework_controls');
}

/**
 * @return array<string, mixed>
 */
function ce_li_migration_default_options(): array
{
    return [
        'dry_run' => false,
        'batch_size' => 200,
        'limit' => 0,
        'offset' => 0,
        'validate_only' => false,
        'force' => false,
        'include_already_controlled' => false,
        'user_id' => 0,
        'log' => static function (string $line): void {
            if (php_sapi_name() === 'cli') {
                fwrite(STDOUT, $line . PHP_EOL);
            }
        },
    ];
}

/**
 * Derive OCE (0–1) so layered snap(L0 × (1 − OCE)) matches target discrete level.
 * With DE=0, runtime CE equals OCE (Option 2).
 */
function ce_li_migration_derive_oce_axis(float $l0, int $target_discrete): float
{
    $l0 = max(1.0, min(5.0, $l0));
    $target = max(1, min(5, $target_discrete));

    if ($target >= (int) ceil($l0 - CE_LI_MIGRATION_EPS)) {
        return 0.0;
    }

    $lo = 0.0;
    $hi = 1.0;
    for ($i = 0; $i < 64; $i++) {
        $mid = ($lo + $hi) / 2.0;
        $cont = $l0 * (1.0 - $mid);
        $snap = ce_snap_to_level($cont);
        if ($snap > $target) {
            $lo = $mid;
        } elseif ($snap < $target) {
            $hi = $mid;
        } else {
            return max(0.0, min(1.0, $mid));
        }
    }

    if ($l0 > CE_LI_MIGRATION_EPS) {
        return max(0.0, min(1.0, 1.0 - ($target / $l0)));
    }

    return 0.0;
}

/**
 * Linear fallback formula from user spec (continuous axis).
 *
 * @return array{oce_l: float, oce_i: float}
 */
function ce_li_migration_derive_oce_linear(int $l0, int $i0, int $lc, int $ic): array
{
    $oce_l = 0.0;
    $oce_i = 0.0;

    if ($l0 > 0) {
        $oce_l = 1.0 - ($lc / $l0);
        if ($lc > $l0) {
            $oce_l = 0.0;
        }
    }
    if ($i0 > 0) {
        $oce_i = 1.0 - ($ic / $i0);
        if ($ic > $i0) {
            $oce_i = 0.0;
        }
    }

    return [
        'oce_l' => max(0.0, min(1.0, $oce_l)),
        'oce_i' => max(0.0, min(1.0, $oce_i)),
    ];
}

function ce_li_migration_derive_oce(int $l0, int $i0, int $lc, int $ic): array
{
    return [
        'oce_l' => ce_li_migration_derive_oce_axis((float) max(1, $l0), $lc),
        'oce_i' => ce_li_migration_derive_oce_axis((float) max(1, $i0), $ic),
    ];
}

function ce_li_migration_get_or_create_pseudo_control(): int
{
    if (function_exists('get_setting')) {
        $stored = (int) get_setting(CE_LI_MIGRATION_SETTING_CONTROL_ID, '0');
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
        'SELECT id FROM framework_controls
         WHERE control_number = :num AND deleted = 0
         ORDER BY id ASC LIMIT 1'
    );
    $stmt->bindValue(':num', CE_LI_MIGRATION_PSEUDO_NUMBER, PDO::PARAM_STR);
    $stmt->execute();
    $existing = (int) $stmt->fetchColumn();
    if ($existing > 0) {
        db_close($db);
        if (function_exists('update_or_insert_setting')) {
            update_or_insert_setting(CE_LI_MIGRATION_SETTING_CONTROL_ID, (string) $existing);
        }

        return $existing;
    }

    $description = 'Auto-generated during L/I → CE migration (Option A pseudo control). DE=0; OCE derived per risk.';
    $has_de = field_exists_in_table('ce_design_percent', 'framework_controls');
    $has_split = function_exists('ce_design_has_split_de_columns') && ce_design_has_split_de_columns();
    $has_implicit = field_exists_in_table('is_implicit', 'framework_controls');
    $has_def_source = field_exists_in_table('definition_source', 'framework_controls');

    $cols = ['short_name', 'long_name', 'description', 'control_number', 'control_status', 'deleted'];
    $vals = [':short_name', ':long_name', ':description', ':control_number', '1', '0'];
    if ($has_de) {
        $cols[] = 'ce_design_percent';
        $vals[] = '0';
    }
    if ($has_split) {
        $cols[] = 'de_l';
        $cols[] = 'de_i';
        $vals[] = '0';
        $vals[] = '0';
    }
    if ($has_implicit) {
        $cols[] = 'is_implicit';
        $vals[] = '1';
    }
    if ($has_def_source) {
        $cols[] = 'definition_source';
        $vals[] = "'imported'";
    }

    $sql = 'INSERT INTO framework_controls (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':short_name', CE_LI_MIGRATION_PSEUDO_NAME, PDO::PARAM_STR);
    $stmt->bindValue(':long_name', CE_LI_MIGRATION_PSEUDO_NAME, PDO::PARAM_STR);
    $stmt->bindValue(':description', $description, PDO::PARAM_STR);
    $stmt->bindValue(':control_number', CE_LI_MIGRATION_PSEUDO_NUMBER, PDO::PARAM_STR);
    $stmt->execute();
    $control_id = (int) $db->lastInsertId();
    db_close($db);

    if ($control_id > 0 && function_exists('update_or_insert_setting')) {
        update_or_insert_setting(CE_LI_MIGRATION_SETTING_CONTROL_ID, (string) $control_id);
    }

    return $control_id;
}

function ce_li_migration_count_current_controls(int $internal_risk_id): int
{
    if ($internal_risk_id <= 0) {
        return 0;
    }

    $count = 0;
    if (table_exists('risk_control_effectiveness')) {
        $db = db_open();
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM risk_control_effectiveness
             WHERE risk_id = :rid AND status = 'current' AND control_id > 0"
        );
        $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();
        db_close($db);
    }

    if ($count > 0) {
        return $count;
    }

    if (!table_exists('mitigations') || !table_exists('mitigation_to_controls')) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM mitigation_to_controls mtc
         INNER JOIN mitigations m ON m.id = mtc.mitigation_id
         WHERE m.risk_id = :rid'
    );
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $count = (int) $stmt->fetchColumn();
    db_close($db);

    return $count;
}

/**
 * @return array<string, mixed>|null
 */
function ce_li_migration_load_risk_row(int $internal_risk_id): ?array
{
    if ($internal_risk_id <= 0 || !table_exists('risk_scoring')) {
        return null;
    }

    $rs_select = 'rs.id, rs.CLASSIC_likelihood, rs.CLASSIC_impact, rs.current_likelihood, rs.current_impact, rs.current_risk, rs.calculated_risk';
    if (field_exists_in_table('ce_migrated', 'risk_scoring')) {
        $rs_select .= ', rs.ce_migrated';
    }
    if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $rs_select .= ', rs.manual_override_current';
    }

    $has_calc_method = table_exists('risks') && field_exists_in_table('calculation_method', 'risks');
    $join = $has_calc_method
        ? 'LEFT JOIN risks r ON r.id = rs.id'
        : '';
    $extra = $has_calc_method ? ', r.calculation_method' : '';

    $db = db_open();
    $stmt = $db->prepare("SELECT {$rs_select}{$extra} FROM risk_scoring rs {$join} WHERE rs.id = :id LIMIT 1");
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: null;
}

/**
 * Link the pseudo control to a risk via mitigation record.
 * Returns the mitigation_id on success (needed for rollback), or 0 on failure.
 */
function ce_li_migration_link_pseudo_control(int $internal_risk_id, int $control_id, int $user_id = 0): int
{
    if ($internal_risk_id <= 0 || $control_id <= 0) {
        return 0;
    }

    if (!function_exists('ce_mitigation_ensure_record')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    $mitigation_id = ce_mitigation_ensure_record($internal_risk_id, $user_id);
    if ($mitigation_id <= 0) {
        return 0;
    }

    if (!function_exists('ce_implicit_link_to_mitigation')) {
        require_once realpath(__DIR__ . '/ce_implicit_controls.php');
    }
    ce_implicit_link_to_mitigation($mitigation_id, $control_id);

    return $mitigation_id;
}

function ce_li_migration_upsert_oce(
    int $internal_risk_id,
    int $control_id,
    float $oce_l,
    float $oce_i
): bool {
    $seen = [];

    return ce_upsert_control_effectiveness(
        $internal_risk_id,
        $control_id,
        $oce_l,
        $oce_i,
        'current',
        $seen,
        null,
        null,
        CE_SOURCE_MANUAL,
        CE_SOURCE_MANUAL,
        CE_SOURCE_MANUAL,
        null,
        null,
        null,
        null,
        null,
        null,
        max($oce_l, $oce_i),
        null,
        true
    );
}

function ce_li_migration_mark_migrated(int $internal_risk_id): void
{
    if ($internal_risk_id <= 0 || !ce_li_migration_schema_ready()) {
        return;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risk_scoring SET ce_migrated = 1 WHERE id = :id');
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

/**
 * Transition a risk from LI_BASED (manual override) to CE_BASED.
 * Called AFTER inserting the OCE, BEFORE validation, so get_risk_scores() uses the CE engine.
 */
function ce_li_migration_transition_to_ce(int $internal_risk_id): void
{
    if ($internal_risk_id <= 0) {
        return;
    }

    $db = db_open();

    if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $stmt = $db->prepare('UPDATE risk_scoring SET manual_override_current = 0 WHERE id = :id');
        $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    if (table_exists('risks') && field_exists_in_table('calculation_method', 'risks')) {
        $stmt = $db->prepare("UPDATE risks SET calculation_method = 'CE_BASED' WHERE id = :id");
        $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    db_close($db);
}

/**
 * Rollback a failed migration attempt: remove RCE entry, unlink control from mitigation,
 * and restore the LI_BASED flags so the risk is unchanged.
 */
function ce_li_migration_rollback_migration(int $internal_risk_id, int $control_id, int $mitigation_id): void
{
    if ($internal_risk_id <= 0) {
        return;
    }

    $db = db_open();

    // Remove the OCE entry
    if (table_exists('risk_control_effectiveness')) {
        $stmt = $db->prepare(
            "DELETE FROM risk_control_effectiveness
             WHERE risk_id = :rid AND control_id = :cid AND status = 'current'"
        );
        $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    // Remove the mitigation → control link
    if ($mitigation_id > 0 && table_exists('mitigation_to_controls')) {
        $stmt = $db->prepare(
            'DELETE FROM mitigation_to_controls WHERE mitigation_id = :mid AND control_id = :cid'
        );
        $stmt->bindValue(':mid', $mitigation_id, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    // Restore manual_override_current = 1
    if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $stmt = $db->prepare('UPDATE risk_scoring SET manual_override_current = 1 WHERE id = :id');
        $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    // Restore calculation_method = LI_BASED
    if (table_exists('risks') && field_exists_in_table('calculation_method', 'risks')) {
        $stmt = $db->prepare("UPDATE risks SET calculation_method = 'LI_BASED' WHERE id = :id");
        $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    db_close($db);
}

/**
 * @return array{ok: bool, l: int, i: int, score: float, message?: string}
 */
function ce_li_migration_validate_risk_scores(int $internal_risk_id, int $expected_l, int $expected_i, float $expected_score): array
{
    $display = function_exists('get_display_risk_id') ? (int) get_display_risk_id($internal_risk_id) : $internal_risk_id;
    if ($display <= 0) {
        return ['ok' => false, 'l' => 0, 'i' => 0, 'score' => 0.0, 'message' => 'invalid display id'];
    }

    $scores = get_risk_scores($display);
    if ($scores === false || !isset($scores['current'])) {
        return ['ok' => false, 'l' => 0, 'i' => 0, 'score' => 0.0, 'message' => 'get_risk_scores failed'];
    }

    $new_l = (int) ($scores['current']['L'] ?? 0);
    $new_i = (int) ($scores['current']['I'] ?? 0);
    $new_score = (float) ($scores['current']['score'] ?? 0);

    $ok = $new_l === $expected_l
        && $new_i === $expected_i
        && abs($new_score - $expected_score) <= 0.01;

    return [
        'ok' => $ok,
        'l' => $new_l,
        'i' => $new_i,
        'score' => $new_score,
        'message' => $ok ? '' : "drift L {$expected_l}/{$new_l} I {$expected_i}/{$new_i} score {$expected_score}/{$new_score}",
    ];
}

/**
 * Migrate one risk (pseudo control + derived OCE).
 *
 * Skip rules (in order):
 *  1. Already CE_BASED in risks.calculation_method → always skip
 *  2. manual_override_current=1 → skip unless --force (all LI_BASED imports have this set)
 *  3. ce_migrated=1 → skip unless --force
 *  4. Has existing controls → skip (unless --include-already-controlled)
 *
 * Model transition (executed BEFORE validation so CE engine is used):
 *  - manual_override_current → 0
 *  - risks.calculation_method → CE_BASED
 *
 * Rollback on validation failure restores original state.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_li_migration_migrate_one(int $internal_risk_id, int $pseudo_control_id, array $options = []): array
{
    $opts = array_merge(ce_li_migration_default_options(), $options);
    $row = ce_li_migration_load_risk_row($internal_risk_id);
    if ($row === null) {
        return ['status' => 'error', 'risk_id' => $internal_risk_id, 'error' => 'risk_not_found'];
    }

    // Always skip risks already using the CE model — they don't need migration.
    $calc_method = (string) ($row['calculation_method'] ?? '');
    if ($calc_method === 'CE_BASED') {
        return ['status' => 'skipped', 'risk_id' => $internal_risk_id, 'reason' => 'already_ce_based'];
    }

    // All LI_BASED imported risks have manual_override_current=1 (set by import).
    // Skip unless --force is passed (which is required for the LI→CE batch migration).
    if (!empty($row['manual_override_current']) && empty($opts['force'])) {
        return ['status' => 'skipped', 'risk_id' => $internal_risk_id, 'reason' => 'manual_override_current'];
    }

    $already = (int) ($row['ce_migrated'] ?? 0);
    if ($already === 1 && empty($opts['force'])) {
        return ['status' => 'skipped', 'risk_id' => $internal_risk_id, 'reason' => 'already_migrated'];
    }

    // Skip risks that already have real (non-pseudo) controls to avoid double-counting.
    $control_count = ce_li_migration_count_current_controls($internal_risk_id);
    if ($control_count > 0 && empty($opts['include_already_controlled'])) {
        if (!$opts['dry_run']) {
            ce_li_migration_mark_migrated($internal_risk_id);
        }

        return [
            'status' => 'skipped',
            'risk_id' => $internal_risk_id,
            'reason' => 'has_controls',
            'control_count' => $control_count,
        ];
    }

    $l0 = max(1, (int) ($row['CLASSIC_likelihood'] ?? 1));
    $i0 = max(1, (int) ($row['CLASSIC_impact'] ?? 1));
    $lc = max(1, (int) ($row['current_likelihood'] ?? $l0));
    $ic = max(1, (int) ($row['current_impact'] ?? $i0));
    $expected_score = (float) ($row['current_risk'] ?? ($lc * $ic));

    $oce = ce_li_migration_derive_oce($l0, $i0, $lc, $ic);

    if ($opts['validate_only']) {
        return [
            'status' => 'validate',
            'risk_id' => $internal_risk_id,
            'oce_l' => $oce['oce_l'],
            'oce_i' => $oce['oce_i'],
            'expected_l' => $lc,
            'expected_i' => $ic,
        ];
    }

    if ($opts['dry_run']) {
        return [
            'status' => 'dry_run',
            'risk_id' => $internal_risk_id,
            'oce_l' => $oce['oce_l'],
            'oce_i' => $oce['oce_i'],
            'expected_l' => $lc,
            'expected_i' => $ic,
            'l0' => $l0,
            'i0' => $i0,
        ];
    }

    // --- Write phase (all steps below can be rolled back on failure) ---

    $mitigation_id = ce_li_migration_link_pseudo_control($internal_risk_id, $pseudo_control_id, (int) $opts['user_id']);
    if ($mitigation_id <= 0) {
        return ['status' => 'error', 'risk_id' => $internal_risk_id, 'error' => 'mitigation_link_failed'];
    }

    if (!ce_li_migration_upsert_oce($internal_risk_id, $pseudo_control_id, $oce['oce_l'], $oce['oce_i'])) {
        ce_li_migration_rollback_migration($internal_risk_id, $pseudo_control_id, $mitigation_id);

        return ['status' => 'error', 'risk_id' => $internal_risk_id, 'error' => 'rce_upsert_failed'];
    }

    // Transition the risk from LI_BASED → CE_BASED BEFORE validation.
    // Without this step, get_risk_scores() returns the stored L/I (manual override path)
    // instead of computing through the CE engine — making validation trivially true.
    ce_li_migration_transition_to_ce($internal_risk_id);

    // Recompute stored scores using the CE engine (now that manual_override is cleared).
    if (!function_exists('ce_incremental_enabled')) {
        require_once realpath(__DIR__ . '/ce_incremental.php');
    }
    if (function_exists('ce_incremental_enabled') && ce_incremental_enabled()) {
        if (!function_exists('ce_full_recompute')) {
            require_once realpath(__DIR__ . '/ce_incremental.php');
        }
        ce_full_recompute($internal_risk_id, true);
    } elseif (function_exists('persist_risk_scores_from_ce_impl')) {
        $display = (int) get_display_risk_id($internal_risk_id);
        persist_risk_scores_from_ce_impl($display > 0 ? $display : $internal_risk_id);
    }

    // Validate: CE engine must reproduce the original stored current L/I exactly.
    $validation = ce_li_migration_validate_risk_scores($internal_risk_id, $lc, $ic, $expected_score);
    if (!$validation['ok']) {
        // CE engine produced different values → rollback everything.
        ce_li_migration_rollback_migration($internal_risk_id, $pseudo_control_id, $mitigation_id);

        return [
            'status' => 'failed_validation',
            'risk_id' => $internal_risk_id,
            'error' => $validation['message'] ?? 'drift',
            'oce_l' => $oce['oce_l'],
            'oce_i' => $oce['oce_i'],
            'l0' => $l0,
            'lc' => $lc,
            'i0' => $i0,
            'ic' => $ic,
        ];
    }

    ce_li_migration_mark_migrated($internal_risk_id);

    return [
        'status' => 'migrated',
        'risk_id' => $internal_risk_id,
        'oce_l' => $oce['oce_l'],
        'oce_i' => $oce['oce_i'],
        'expected_l' => $lc,
        'expected_i' => $ic,
        'expected_score' => $expected_score,
    ];
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_li_migration_run(array $options = []): array
{
    $opts = array_merge(ce_li_migration_default_options(), $options);
    $log = $opts['log'];

    if (!ce_li_migration_schema_ready()) {
        return ['ok' => false, 'error' => 'schema_not_ready', 'message' => 'Run upgrade 20260745-001 first'];
    }

    $pseudo_id = ce_li_migration_get_or_create_pseudo_control();
    if ($pseudo_id <= 0) {
        return ['ok' => false, 'error' => 'pseudo_control_failed'];
    }

    $log('[CE_LI_MIGRATION] pseudo_control_id=' . $pseudo_id);

    $db = db_open();

    // Only select LI_BASED risks — CE_BASED risks are already on the right model.
    $has_calc_col = table_exists('risks') && field_exists_in_table('calculation_method', 'risks');
    if ($has_calc_col) {
        $sql = "SELECT rs.id FROM risk_scoring rs
                INNER JOIN risks r ON r.id = rs.id
                WHERE r.calculation_method = 'LI_BASED'";
    } else {
        $sql = 'SELECT rs.id FROM risk_scoring rs WHERE 1=1';
    }

    if (empty($opts['force'])) {
        $sql .= ' AND (rs.ce_migrated IS NULL OR rs.ce_migrated = 0)';
    }
    $sql .= ' ORDER BY rs.id ASC';
    if ((int) $opts['limit'] > 0) {
        $sql .= ' LIMIT ' . (int) $opts['limit'];
        if ((int) $opts['offset'] > 0) {
            $sql .= ' OFFSET ' . (int) $opts['offset'];
        }
    }
    $ids = $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    db_close($db);

    $stats = [
        'total' => count($ids),
        'migrated' => 0,
        'skipped' => 0,
        'failed' => 0,
        'dry_run' => 0,
        'failed_ids' => [],
    ];

    $batch_size = max(1, (int) $opts['batch_size']);
    $batch = [];

    foreach ($ids as $rid) {
        $internal = (int) $rid;
        if ($internal <= 0) {
            continue;
        }

        $result = ce_li_migration_migrate_one($internal, $pseudo_id, $opts);
        $batch[] = $result;

        switch ($result['status']) {
            case 'migrated':
                $stats['migrated']++;
                break;
            case 'dry_run':
                $stats['dry_run']++;
                break;
            case 'skipped':
                $stats['skipped']++;
                break;
            case 'failed_validation':
                $stats['failed']++;
                $stats['failed_ids'][] = $internal;
                $log('[FAIL:DRIFT] risk ' . $internal . ': ' . ($result['error'] ?? 'drift'));
                break;
            default:
                $stats['failed']++;
                $stats['failed_ids'][] = $internal;
                $log('[FAIL] risk ' . $internal . ': ' . ($result['error'] ?? $result['status']));
        }

        if (count($batch) >= $batch_size) {
            $log('[batch] processed ' . count($batch) . ' risks...');
            $batch = [];
        }
    }

    if (!$opts['dry_run'] && !$opts['validate_only'] && $stats['failed'] === 0 && function_exists('update_or_insert_setting')) {
        update_or_insert_setting('ce_design_operating_model', '1');
        update_or_insert_setting('risk_scoring_engine', 'control_effectiveness');
        update_or_insert_setting(CE_LI_MIGRATION_SETTING_COMPLETE, gmdate('c'));
        $log('[MIGRATION_COMPLETE] total_risks=' . $stats['total'] . ' migrated=' . $stats['migrated'] . ' skipped=' . $stats['skipped']);
    }

    return [
        'ok' => $stats['failed'] === 0,
        'pseudo_control_id' => $pseudo_id,
        'stats' => $stats,
    ];
}

/**
 * Post-migration drift audit for all ce_migrated risks.
 * These risks are CE_BASED (manual_override cleared), so get_risk_scores() uses the CE engine.
 *
 * @return list<int>
 */
function ce_li_migration_audit_drift(int $limit = 0): array
{
    if (!ce_li_migration_schema_ready()) {
        return [];
    }

    $db = db_open();
    $sql = 'SELECT rs.id, rs.current_likelihood, rs.current_impact, rs.current_risk
            FROM risk_scoring rs
            WHERE rs.ce_migrated = 1
            ORDER BY rs.id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $failed = [];
    foreach ($rows as $row) {
        $internal = (int) ($row['id'] ?? 0);
        if ($internal <= 0) {
            continue;
        }
        $check = ce_li_migration_validate_risk_scores(
            $internal,
            (int) ($row['current_likelihood'] ?? 0),
            (int) ($row['current_impact'] ?? 0),
            (float) ($row['current_risk'] ?? 0)
        );
        if (!$check['ok']) {
            $failed[] = $internal;
        }
    }

    return $failed;
}
