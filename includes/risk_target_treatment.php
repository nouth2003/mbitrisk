<?php

require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Target Risk treatment strategy, validation, and audit logging.
 *
 * Target L/I live on risk_scoring (1–5 scale). Target CE lives on
 * risk_control_effectiveness (status = planned). This module adds explicit
 * treatment workflow fields on mitigations plus target_risk_audit_log.
 */

const RISK_TREATMENT_MITIGATE = 'mitigate';
const RISK_TREATMENT_AVOID = 'avoid';
const RISK_TREATMENT_TRANSFER = 'transfer';
const RISK_TREATMENT_ACCEPT = 'accept';

/** Minimum L/I when strategy = avoid (1–5 grid; spec 0.1 ≈ level 1). */
const RISK_TARGET_AVOID_LI_LEVEL = 1;

function risk_target_treatment_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = function_exists('field_exists_in_table')
        && field_exists_in_table('treatment_strategy', 'mitigations');

    return $ready;
}

function risk_target_audit_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (function_exists('ce_field_exists_in_table_compute')) {
        $ready = (bool) ce_field_exists_in_table_compute('id', 'target_risk_audit_log');
    } elseif (function_exists('table_exists')) {
        $ready = (bool) table_exists('target_risk_audit_log');
    } else {
        $ready = false;
    }

    return $ready;
}

/**
 * @return string mitigate|avoid|transfer|accept
 */
function risk_target_treatment_normalize(?string $raw): string
{
    $raw = strtolower(trim((string) $raw));
    if (in_array($raw, [RISK_TREATMENT_MITIGATE, RISK_TREATMENT_AVOID, RISK_TREATMENT_TRANSFER, RISK_TREATMENT_ACCEPT], true)) {
        return $raw;
    }

    $localized = [
        'giảm thiểu' => RISK_TREATMENT_MITIGATE,
        'giảm thiểu rủi ro' => RISK_TREATMENT_MITIGATE,
        'mitigate risk' => RISK_TREATMENT_MITIGATE,
        'tránh' => RISK_TREATMENT_AVOID,
        'tránh rủi ro' => RISK_TREATMENT_AVOID,
        'loại bỏ' => RISK_TREATMENT_AVOID,
        'loại bỏ rủi ro' => RISK_TREATMENT_AVOID,
        'chuyển giao' => RISK_TREATMENT_TRANSFER,
        'chuyển nhượng' => RISK_TREATMENT_TRANSFER,
        'chuyển giao rủi ro' => RISK_TREATMENT_TRANSFER,
        'chấp nhận' => RISK_TREATMENT_ACCEPT,
        'chấp nhận rủi ro' => RISK_TREATMENT_ACCEPT,
    ];
    foreach ($localized as $needle => $slug) {
        if ($raw === $needle || strpos($raw, $needle) !== false) {
            return $slug;
        }
    }

    if (strpos($raw, 'avoid') !== false) {
        return RISK_TREATMENT_AVOID;
    }
    if (strpos($raw, 'transfer') !== false) {
        return RISK_TREATMENT_TRANSFER;
    }
    if (strpos($raw, 'accept') !== false) {
        return RISK_TREATMENT_ACCEPT;
    }
    if (strpos($raw, 'mitigat') !== false) {
        return RISK_TREATMENT_MITIGATE;
    }

    return RISK_TREATMENT_MITIGATE;
}

/**
 * @return array<string, string>
 */
function risk_target_treatment_labels(): array
{
    global $lang;

    return [
        RISK_TREATMENT_MITIGATE => $lang['TreatmentStrategyMitigate'] ?? 'Mitigate',
        RISK_TREATMENT_AVOID => $lang['TreatmentStrategyAvoid'] ?? 'Avoid',
        RISK_TREATMENT_TRANSFER => $lang['TreatmentStrategyTransfer'] ?? 'Transfer',
        RISK_TREATMENT_ACCEPT => $lang['TreatmentStrategyAccept'] ?? 'Accept',
    ];
}

/**
 * Infer treatment slug from legacy planning_strategy lookup value.
 */
function risk_target_treatment_from_planning_strategy(int $planning_strategy_value): string
{
    if ($planning_strategy_value <= 0 || !function_exists('get_name_by_value')) {
        return RISK_TREATMENT_MITIGATE;
    }

    $name = strtolower(trim((string) get_name_by_value('planning_strategy', $planning_strategy_value)));
    if ($name === '') {
        return RISK_TREATMENT_MITIGATE;
    }
    if (strpos($name, 'avoid') !== false) {
        return RISK_TREATMENT_AVOID;
    }
    if (strpos($name, 'transfer') !== false) {
        return RISK_TREATMENT_TRANSFER;
    }
    if (strpos($name, 'accept') !== false) {
        return RISK_TREATMENT_ACCEPT;
    }

    return RISK_TREATMENT_MITIGATE;
}

/**
 * Map treatment slug → planning_strategy lookup value (best match by name).
 */
function risk_target_treatment_to_planning_strategy_value(string $slug): int
{
    $slug = risk_target_treatment_normalize($slug);

    $db = db_open();
    $stmt = $db->query('SELECT value, name FROM planning_strategy ORDER BY value ASC');
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    db_close($db);

    if ($rows === []) {
        return 0;
    }

    foreach ($rows as $row) {
        $value = (int) ($row['value'] ?? 0);
        if ($value <= 0) {
            continue;
        }
        if (risk_target_treatment_from_planning_strategy($value) === $slug) {
            return $value;
        }
    }

    return (int) ($rows[0]['value'] ?? 0);
}

/**
 * Whether target L/I is editable in the Target Risk risk-flow card.
 */
function risk_target_li_edit_enabled(int $internal_risk_id): bool
{
    // Phase 4: manual Target Likelihood/Impact entry removed — Target = f(CE).
    if (!function_exists('ce_manual_target_li_writes_disabled')) {
        require_once realpath(__DIR__ . '/ce_manual_target_to_ce.php');
    }
    if (function_exists('ce_manual_target_li_writes_disabled') && ce_manual_target_li_writes_disabled()) {
        return false;
    }

    if ($internal_risk_id <= 0) {
        return false;
    }
    if (!function_exists('risk_get_calculation_method')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }

    $method = risk_get_calculation_method($internal_risk_id);
    if (!in_array($method, [RISK_CALC_METHOD_LI_BASED, RISK_CALC_METHOD_CE_BASED], true)) {
        return false;
    }

    if (!function_exists('risk_treatment_get_behavior')) {
        require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
    }

    $behavior = risk_treatment_get_behavior(risk_treatment_get_strategy($internal_risk_id));

    return !empty($behavior['allow_target_li']);
}

/**
 * Resolve canonical treatment owner from mitigation row (treatment_owner → target_mitigation_owner → mitigation_owner).
 *
 * @param array<string, mixed> $row
 */
function risk_target_treatment_resolve_owner(array $row): ?int
{
    foreach (['treatment_owner', 'target_mitigation_owner', 'current_mitigation_owner', 'mitigation_owner'] as $key) {
        if (!isset($row[$key]) || $row[$key] === '' || $row[$key] === null) {
            continue;
        }
        $id = (int) $row[$key];
        if ($id > 0) {
            return $id;
        }
    }

    return null;
}

/**
 * @return array<string, mixed>
 */
function risk_target_treatment_load_for_risk(int $display_risk_id): array
{
    $empty = [
        'treatment_strategy' => RISK_TREATMENT_MITIGATE,
        'treatment_justification' => '',
        'treatment_owner' => null,
        'mitigation_team' => '',
        'mitigation_team_name' => '',
        'planning_strategy' => 0,
        'treatment_due_date' => '',
        'treatment_transfer_party' => '',
        'target_li_auto_calculate' => true,
        'treatment_status' => 'draft',
    ];

    if ($display_risk_id <= 0 || !function_exists('get_mitigation_by_id')) {
        return $empty;
    }

    $mitigation = get_mitigation_by_id($display_risk_id);
    if (!is_array($mitigation) || !isset($mitigation[0])) {
        return $empty;
    }

    $row = $mitigation[0];
    $strategy = RISK_TREATMENT_MITIGATE;
    if (risk_target_treatment_schema_ready() && !empty($row['treatment_strategy'])) {
        $strategy = risk_target_treatment_normalize((string) $row['treatment_strategy']);
    } elseif (isset($row['planning_strategy'])) {
        $strategy = risk_target_treatment_from_planning_strategy((int) $row['planning_strategy']);
    }

    $auto = true;
    $internal = risk_parse_input_id($display_risk_id);
    if ($internal > 0 && function_exists('field_exists_in_table') && field_exists_in_table('manual_override_target', 'risk_scoring')) {
        $db = db_open();
        $stmt = $db->prepare('SELECT manual_override_target FROM risk_scoring WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
        $stmt->execute();
        $override = $stmt->fetchColumn();
        db_close($db);
        $auto = !((int) $override === 1);
    }

    return [
        'treatment_strategy' => $strategy,
        'treatment_justification' => (string) ($row['treatment_justification'] ?? ''),
        'treatment_owner' => risk_target_treatment_resolve_owner($row),
        'mitigation_team' => (string) ($row['target_mitigation_team'] ?? ''),
        'mitigation_team_name' => (string) ($row['target_mitigation_team_name'] ?? ''),
        'planning_strategy' => (int) ($row['planning_strategy'] ?? 0),
        'treatment_due_date' => (string) ($row['treatment_due_date'] ?? ''),
        'treatment_transfer_party' => (string) ($row['treatment_transfer_party'] ?? ''),
        'target_li_auto_calculate' => $auto,
        'treatment_status' => function_exists('risk_treatment_normalize_status')
            ? risk_treatment_normalize_status($row['treatment_status'] ?? 'draft')
            : (string) ($row['treatment_status'] ?? 'draft'),
    ];
}

function risk_target_audit_log(
    int $internal_risk_id,
    string $field_changed,
    $old_value,
    $new_value,
    string $reason = '',
    string $evidence = ''
): void {
    if ($internal_risk_id <= 0 || !risk_target_audit_schema_ready()) {
        return;
    }

    $changed_by = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;
    $db = db_open();
    $stmt = $db->prepare('
        INSERT INTO target_risk_audit_log
            (risk_id, field_changed, old_value, new_value, reason, evidence, changed_by)
        VALUES
            (:risk_id, :field_changed, :old_value, :new_value, :reason, :evidence, :changed_by)
    ');
    // Schema uses VARCHAR(50) for field_changed/old_value/new_value; truncate to avoid import failures.
    $field_changed = substr((string) $field_changed, 0, 50);
    $old_str = $old_value === null ? null : substr((string) $old_value, 0, 50);
    $new_str = $new_value === null ? null : substr((string) $new_value, 0, 50);

    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':field_changed', $field_changed, PDO::PARAM_STR);
    $stmt->bindValue(':old_value', $old_str, $old_str === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue(':new_value', $new_str, $new_str === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue(':reason', $reason !== '' ? $reason : null, $reason !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $stmt->bindValue(':evidence', $evidence !== '' ? $evidence : null, $evidence !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $stmt->bindValue(':changed_by', $changed_by, $changed_by === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

/**
 * Current L/I from risk_scoring for validation.
 *
 * @return array{current_l: int|null, current_i: int|null, target_l: int|null, target_i: int|null}
 */
function risk_target_fetch_li_snapshot(int $internal_risk_id): array
{
    $snap = ['current_l' => null, 'current_i' => null, 'target_l' => null, 'target_i' => null];
    if ($internal_risk_id <= 0) {
        return $snap;
    }

    $db = db_open();
    $extra = '';
    if (function_exists('field_exists_in_table') && field_exists_in_table('manual_override_target', 'risk_scoring')) {
        $extra = ', manual_override_target';
    }
    $stmt = $db->prepare('
        SELECT current_likelihood, current_impact, target_likelihood, target_impact' . $extra . '
        FROM risk_scoring
        WHERE id = :id
        LIMIT 1
    ');
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!is_array($row)) {
        return $snap;
    }

    foreach (['current_l' => 'current_likelihood', 'current_i' => 'current_impact', 'target_l' => 'target_likelihood', 'target_i' => 'target_impact'] as $k => $col) {
        if (isset($row[$col]) && $row[$col] !== '' && $row[$col] !== null) {
            $snap[$k] = (int) $row[$col];
        }
    }

    $manual_target = !empty($row['manual_override_target']);

    // CE_BASED risks often store L/I only in computed scores, not risk_scoring columns.
    if ($snap['current_l'] === null || $snap['current_i'] === null || (!$manual_target && ($snap['target_l'] === null || $snap['target_i'] === null))) {
        if (!function_exists('get_risk_scores_by_internal_id')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $scores = get_risk_scores_by_internal_id($internal_risk_id);
        if ($scores !== false && is_array($scores)) {
            if ($snap['current_l'] === null && isset($scores['current']['L']) && (int) $scores['current']['L'] > 0) {
                $snap['current_l'] = (int) $scores['current']['L'];
            }
            if ($snap['current_i'] === null && isset($scores['current']['I']) && (int) $scores['current']['I'] > 0) {
                $snap['current_i'] = (int) $scores['current']['I'];
            }
            if (!$manual_target && $snap['target_l'] === null && isset($scores['target']['L']) && (int) $scores['target']['L'] > 0) {
                $snap['target_l'] = (int) $scores['target']['L'];
            }
            if (!$manual_target && $snap['target_i'] === null && isset($scores['target']['I']) && (int) $scores['target']['I'] > 0) {
                $snap['target_i'] = (int) $scores['target']['I'];
            }
        }
    }

    return $snap;
}

/**
 * Persist manual target L/I to risk_scoring (CE_BASED and LI_BASED; bypasses legacy assessment gate).
 */
function risk_target_persist_li_to_scoring(int $internal_risk_id, int $new_l, int $new_i): bool
{
    if (!function_exists('ce_manual_target_li_writes_disabled')) {
        require_once realpath(__DIR__ . '/ce_manual_target_to_ce.php');
    }
    if (function_exists('ce_manual_target_li_writes_disabled') && ce_manual_target_li_writes_disabled()) {
        if (function_exists('log_event')) {
            log_event('DEPRECATED_MANUAL_TARGET_LI_WRITE', [
                'internal_risk_id' => $internal_risk_id,
                'message' => 'Blocked persist of target_likelihood/target_impact under Phase 4 CE SSOT',
            ]);
        }

        return false;
    }
    if ($internal_risk_id <= 0) {
        return false;
    }

    if (!function_exists('strategy_guard_before_target_li_write')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
    }
    $li_guard = strategy_guard_before_target_li_write($internal_risk_id, $new_l, $new_i);
    if (!$li_guard['allowed']) {
        return false;
    }
    if ($li_guard['forced_l'] !== null && $li_guard['forced_i'] !== null) {
        $new_l = (int) $li_guard['forced_l'];
        $new_i = (int) $li_guard['forced_i'];
    }

    if (!function_exists('field_exists_in_table')
        || !field_exists_in_table('target_likelihood', 'risk_scoring')
        || !field_exists_in_table('target_impact', 'risk_scoring')) {
        return false;
    }

    $new_l = max(1, min(5, $new_l));
    $new_i = max(1, min(5, $new_i));

    if (!function_exists('ce_target_risk_column')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }
    if (!function_exists('risk_mode_scores_from_legs')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }

    $row = function_exists('risk_fetch_scoring_row_for_li')
        ? risk_fetch_scoring_row_for_li($internal_risk_id)
        : false;

    $classic_l = max(1, min(5, (int) ($row['CLASSIC_likelihood'] ?? 1)));
    $classic_i = max(1, min(5, (int) ($row['CLASSIC_impact'] ?? 1)));
    $cur_l = max(1, min(5, (int) ($row['current_likelihood'] ?? $classic_l)));
    $cur_i = max(1, min(5, (int) ($row['current_impact'] ?? $classic_i)));

    if (!is_array($row) || ($row['current_likelihood'] ?? '') === '' || ($row['current_impact'] ?? '') === '') {
        if (function_exists('get_risk_scores_by_internal_id')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
            $scores = get_risk_scores_by_internal_id($internal_risk_id);
            if ($scores !== false && is_array($scores)) {
                $cur_l = max(1, min(5, (int) ($scores['current']['L'] ?? $cur_l)));
                $cur_i = max(1, min(5, (int) ($scores['current']['I'] ?? $cur_i)));
            }
        }
    }

    $target_score = risk_mode_scores_from_legs($cur_l, $cur_i, $new_l, $new_i)['target'];
    $target_col = ce_target_risk_column();

    $sets = [
        'target_likelihood = :target_likelihood',
        'target_impact = :target_impact',
        $target_col . ' = :target_risk',
    ];

    if ($target_col !== 'residual_risk_new' && field_exists_in_table('residual_risk_new', 'risk_scoring')) {
        $sets[] = 'residual_risk_new = :residual_risk_new';
    }

    if (field_exists_in_table('manual_override_target', 'risk_scoring')) {
        $sets[] = 'manual_override_target = 1';
    }

    $assessed_by = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;
    $now = date('Y-m-d H:i:s');
    if (field_exists_in_table('target_assessed_by', 'risk_scoring')) {
        $sets[] = 'target_assessed_by = :target_assessed_by';
    }
    if (field_exists_in_table('target_assessed_at', 'risk_scoring')) {
        $sets[] = 'target_assessed_at = :target_assessed_at';
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id');
    $stmt->bindValue(':target_likelihood', $new_l, PDO::PARAM_INT);
    $stmt->bindValue(':target_impact', $new_i, PDO::PARAM_INT);
    $stmt->bindValue(':target_risk', $target_score, PDO::PARAM_STR);
    if ($target_col !== 'residual_risk_new' && field_exists_in_table('residual_risk_new', 'risk_scoring')) {
        $stmt->bindValue(':residual_risk_new', $target_score, PDO::PARAM_STR);
    }
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    if (field_exists_in_table('target_assessed_by', 'risk_scoring')) {
        if ($assessed_by === null) {
            $stmt->bindValue(':target_assessed_by', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':target_assessed_by', $assessed_by, PDO::PARAM_INT);
        }
    }
    if (field_exists_in_table('target_assessed_at', 'risk_scoring')) {
        $stmt->bindValue(':target_assessed_at', $now, PDO::PARAM_STR);
    }

    $ok = $stmt->execute();
    db_close($db);

    if ($ok) {
        if (!function_exists('ce_cache_mark_dirty')) {
            require_once realpath(__DIR__ . '/ce_event_state_cache.php');
        }
        if (function_exists('ce_cache_mark_dirty')) {
            ce_cache_mark_dirty(risk_get_display_id((int) $internal_risk_id));
        }
        if (function_exists('ce_risk_bust_score_caches')) {
            require_once realpath(__DIR__ . '/ce_risk_calculator.php');
            ce_risk_bust_score_caches(risk_get_display_id((int) $internal_risk_id));
        }
        if (isset($GLOBALS['ce_mitigation_by_display_cache']) && is_array($GLOBALS['ce_mitigation_by_display_cache'])) {
            unset($GLOBALS['ce_mitigation_by_display_cache'][risk_get_display_id((int) $internal_risk_id)]);
        }
    }

    if ($ok && function_exists('add_target_risk_scoring_history')) {
        add_target_risk_scoring_history($internal_risk_id, (float) $target_score);
    }

    return (bool) $ok;
}

/**
 * Whether POST includes an explicit manual target L/I adjustment.
 */
function risk_target_post_has_manual_li_adjustment(array $post): bool
{
    if (trim((string) ($post['target_risk_adjustment_reason'] ?? '')) === '') {
        return false;
    }

    return array_key_exists('target_likelihood', $post) && array_key_exists('target_impact', $post);
}

/**
 * @return true|string
 */
function risk_target_validate_li_change(
    int $internal_risk_id,
    int $new_l,
    int $new_i,
    string $strategy,
    ?int $proposed_l = null,
    ?int $proposed_i = null
) {
    $strategy = risk_target_treatment_normalize($strategy);
    $snap = risk_target_fetch_li_snapshot($internal_risk_id);
    $cur_l = $snap['current_l'];
    $cur_i = $snap['current_i'];
    $check_l = $proposed_l ?? $new_l;
    $check_i = $proposed_i ?? $new_i;

    if ($strategy === RISK_TREATMENT_ACCEPT) {
        return true;
    }

    if ($cur_l !== null && $check_l > $cur_l) {
        return 'Target likelihood cannot exceed current likelihood unless strategy is Accept.';
    }
    if ($cur_i !== null && $check_i > $cur_i) {
        return 'Target impact cannot exceed current impact unless strategy is Accept.';
    }

    $cur_score = ($cur_l !== null && $cur_i !== null) ? $cur_l * $cur_i : null;
    $tgt_score = $check_l * $check_i;
    if ($cur_score !== null && $tgt_score > $cur_score) {
        return 'Target risk score cannot exceed current risk score unless strategy is Accept.';
    }

    return true;
}

/**
 * Count planned controls linked to risk (target CE rows or mitigation controls).
 */
function risk_target_count_planned_controls(int $display_risk_id, int $mitigation_id): int
{
    $internal = risk_parse_input_id($display_risk_id);
    if ($internal <= 0) {
        return 0;
    }

    if (function_exists('table_exists') && table_exists('risk_control_effectiveness')) {
        $db = db_open();
        $stmt = $db->prepare("
            SELECT COUNT(DISTINCT control_id) FROM risk_control_effectiveness
            WHERE risk_id = :rid AND status = 'planned'
        ");
        $stmt->bindValue(':rid', $internal, PDO::PARAM_INT);
        $stmt->execute();
        $n = (int) $stmt->fetchColumn();
        db_close($db);
        if ($n > 0) {
            return $n;
        }
    }

    if ($mitigation_id <= 0 || !function_exists('table_exists') || !table_exists('mitigation_to_controls')) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(*) FROM mitigation_to_controls WHERE mitigation_id = :mid');
    $stmt->bindValue(':mid', $mitigation_id, PDO::PARAM_INT);
    $stmt->execute();
    $n = (int) $stmt->fetchColumn();
    db_close($db);

    return $n;
}

/**
 * Validate target-risk save payload (strategy + L/I + treatment fields).
 *
 * @return array{valid: bool, errors: string[]}
 */
function risk_target_treatment_validate_save(int $display_risk_id, int $internal_risk_id, array $post, int $mitigation_id = 0): array
{
    if (!function_exists('risk_treatment_validate_by_strategy')) {
        require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
    }

    $strategy = risk_target_treatment_normalize($post['treatment_strategy'] ?? RISK_TREATMENT_MITIGATE);

    return risk_treatment_validate_by_strategy(
        $strategy,
        $post,
        $display_risk_id,
        $internal_risk_id,
        $mitigation_id,
        'full'
    );
}

/**
 * Apply strategy side effects (e.g. avoid → minimum L/I).
 */
function risk_target_treatment_apply_strategy_effects(int $internal_risk_id, string $strategy): void
{
    if (!function_exists('risk_treatment_apply_strategy_migration')) {
        require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
    }

    $strategy = risk_target_treatment_normalize($strategy);
    if ($internal_risk_id <= 0) {
        return;
    }

    $old = risk_treatment_get_strategy($internal_risk_id);
    if ($strategy === RISK_TREATMENT_AVOID) {
        risk_treatment_apply_avoid_effects($internal_risk_id);
    } elseif ($old !== $strategy) {
        risk_treatment_apply_strategy_migration($internal_risk_id, $strategy, $old);
    }
}

/**
 * Persist treatment columns on mitigations from POST.
 */
function risk_target_treatment_persist_from_post(int $internal_risk_id, array $post): void
{
    if ($internal_risk_id <= 0 || !risk_target_treatment_schema_ready()) {
        return;
    }

    $strategy = risk_target_treatment_normalize($post['treatment_strategy'] ?? RISK_TREATMENT_MITIGATE);
    $justification = trim((string) ($post['treatment_justification'] ?? ''));
    $transfer_party = trim((string) ($post['treatment_transfer_party'] ?? ''));
    $treatment_owner = array_key_exists('treatment_owner', $post) && $post['treatment_owner'] !== ''
        ? (int) $post['treatment_owner']
        : null;
    $due_date = trim((string) ($post['treatment_due_date'] ?? ''));
    if ($due_date === '') {
        $due_date = null;
    }

    if (!function_exists('risk_treatment_get_strategy')) {
        require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
    }

    $old_strategy = risk_treatment_get_strategy($internal_risk_id);

    $db = db_open();
    try {
        $db->beginTransaction();
        $lock = $db->prepare('SELECT treatment_strategy FROM mitigations WHERE risk_id = :rid FOR UPDATE');
        $lock->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
        $lock->execute();

        $sql = 'UPDATE mitigations SET treatment_strategy = :strategy, treatment_justification = :justification, treatment_owner = :owner, treatment_due_date = :due_date, treatment_transfer_party = :transfer_party';
        if (risk_treatment_status_schema_ready()) {
            $sql .= ', treatment_status = :treatment_status';
        }
        if (field_exists_in_table('treatment_version', 'mitigations')) {
            $sql .= ', treatment_version = treatment_version + 1';
        }
        $sql .= ' WHERE risk_id = :risk_id';
        $stmt = $db->prepare($sql);
    $stmt->bindValue(':strategy', $strategy, PDO::PARAM_STR);
    $stmt->bindValue(':justification', $justification !== '' ? $justification : null, $justification !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $stmt->bindValue(':owner', $treatment_owner, $treatment_owner === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindValue(':due_date', $due_date, $due_date === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue(':transfer_party', $transfer_party !== '' ? $transfer_party : null, $transfer_party !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    if (risk_treatment_status_schema_ready()) {
        $status = array_key_exists('treatment_status', $post)
            ? risk_treatment_normalize_status($post['treatment_status'])
            : risk_treatment_infer_status($internal_risk_id, (int) ($post['mitigation_id'] ?? 0));
        $stmt->bindValue(':treatment_status', $status, PDO::PARAM_STR);
    }
    $stmt->execute();
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);
        throw $e;
    }
    db_close($db);

    if ($old_strategy !== $strategy) {
        if (!function_exists('audit_log_treatment_event')) {
            require_once realpath(__DIR__ . '/risk_treatment_audit.php');
        }
        audit_log_treatment_event($internal_risk_id, TREATMENT_AUDIT_STRATEGY_CHANGE, [
            'old' => ['strategy' => $old_strategy],
            'new' => ['strategy' => $strategy],
            'reason' => 'Treatment strategy persisted',
        ]);
        if (!function_exists('ce_cache_invalidate_by_risk')) {
            require_once realpath(__DIR__ . '/ce_event_state_cache.php');
        }
        ce_cache_invalidate_by_risk(risk_get_display_id((int) $internal_risk_id));

        if (!function_exists('risk_treatment_apply_strategy_migration')) {
            require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
        }
        risk_treatment_apply_strategy_migration($internal_risk_id, $strategy, $old_strategy);
    }

    risk_target_treatment_sync_legacy_fields($internal_risk_id, $strategy, $treatment_owner);
}

/**
 * Keep legacy planning_strategy / target_mitigation_owner aligned with treatment fields.
 */
function risk_target_treatment_sync_legacy_fields(int $internal_risk_id, string $strategy, ?int $treatment_owner): void
{
    if ($internal_risk_id <= 0) {
        return;
    }

    $planning_value = risk_target_treatment_to_planning_strategy_value($strategy);

    $db = db_open();
    $stmt = $db->prepare('
        UPDATE mitigations SET
            planning_strategy = :planning_strategy,
            target_mitigation_owner = :target_owner
        WHERE risk_id = :risk_id
    ');
    $stmt->bindValue(':planning_strategy', $planning_value, PDO::PARAM_INT);
    $stmt->bindValue(':target_owner', $treatment_owner, $treatment_owner === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

/**
 * Merge treatment POST fields into target-risk mitigation payload (legacy field sync).
 *
 * @param array<string, mixed> $target_post
 */
function risk_target_treatment_merge_legacy_post(int $internal_risk_id, array &$target_post, array $post): void
{
    if ($internal_risk_id <= 0) {
        return;
    }

    $strategy = risk_target_treatment_normalize($post['treatment_strategy'] ?? RISK_TREATMENT_MITIGATE);
    $target_post['planning_strategy'] = risk_target_treatment_to_planning_strategy_value($strategy);

    if (array_key_exists('treatment_owner', $post)) {
        $owner = trim((string) $post['treatment_owner']);
        // Never blank out target owner from an empty treatment_owner POST (Select2/hydration race).
        if ($owner !== '' && (int) $owner > 0) {
            $target_post['target_mitigation_owner'] = (int) $owner;
        }
    }
}

/**
 * Toggle manual vs CE-derived target L/I.
 */
function risk_target_apply_auto_calculate_flag(int $internal_risk_id, array $post): void
{
    if ($internal_risk_id <= 0 || !function_exists('field_exists_in_table') || !field_exists_in_table('manual_override_target', 'risk_scoring')) {
        return;
    }

    if (risk_target_post_has_manual_li_adjustment($post)) {
        return;
    }

    $auto = !empty($post['target_li_auto_calculate']) && (string) $post['target_li_auto_calculate'] !== '0';
    $manual = $auto ? 0 : 1;

    $db = db_open();
    $stmt = $db->prepare('UPDATE risk_scoring SET manual_override_target = :manual WHERE id = :id');
    $stmt->bindValue(':manual', $manual, PDO::PARAM_INT);
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    if ($auto && function_exists('persist_risk_scores_from_ce')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        persist_risk_scores_from_ce(risk_get_display_id((int) $internal_risk_id));
    }
}
