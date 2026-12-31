<?php

require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Strategy-driven treatment engine — single source of truth for behavior rules.
 *
 * Strategy lives on mitigations.treatment_strategy. Target L/I on risk_scoring.
 * Planned controls on risk_control_effectiveness (status=planned).
 */

const RISK_TREATMENT_STATUS_DRAFT = 'draft';
const RISK_TREATMENT_STATUS_PLANNED = 'planned';
const RISK_TREATMENT_STATUS_IN_PROGRESS = 'in_progress';
const RISK_TREATMENT_STATUS_COMPLETED = 'completed';
const RISK_TREATMENT_STATUS_CANCELLED = 'cancelled';

const RISK_TREATMENT_SCORING_INHERIT = 'inherit';
const RISK_TREATMENT_SCORING_FORCED_MIN = 'forced_min';
const RISK_TREATMENT_SCORING_FROZEN = 'frozen';

function risk_treatment_status_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = function_exists('field_exists_in_table')
        && field_exists_in_table('treatment_status', 'mitigations');

    return $ready;
}

/**
 * @return string draft|planned|in_progress|completed|cancelled
 */
function risk_treatment_normalize_status(?string $raw): string
{
    $raw = strtolower(trim((string) $raw));
    $allowed = [
        RISK_TREATMENT_STATUS_DRAFT,
        RISK_TREATMENT_STATUS_PLANNED,
        RISK_TREATMENT_STATUS_IN_PROGRESS,
        RISK_TREATMENT_STATUS_COMPLETED,
        RISK_TREATMENT_STATUS_CANCELLED,
    ];
    if (in_array($raw, $allowed, true)) {
        return $raw;
    }

    return RISK_TREATMENT_STATUS_DRAFT;
}

/**
 * Read canonical treatment strategy for internal risk id.
 */
function risk_treatment_get_strategy(int $internal_risk_id): string
{
    if ($internal_risk_id <= 0) {
        return RISK_TREATMENT_MITIGATE;
    }
    if (!function_exists('risk_target_treatment_load_for_risk')) {
        require_once realpath(__DIR__ . '/risk_target_treatment.php');
    }

    $display_id = risk_get_display_id((int) $internal_risk_id);
    $data = risk_target_treatment_load_for_risk($display_id);

    return risk_target_treatment_normalize($data['treatment_strategy'] ?? RISK_TREATMENT_MITIGATE);
}

/**
 * Strategy behavior matrix for UI, API, scoring, validation.
 *
 * @return array<string, mixed>
 */
function risk_treatment_get_behavior(string $strategy): array
{
    if (!function_exists('risk_target_treatment_normalize')) {
        require_once realpath(__DIR__ . '/risk_target_treatment.php');
    }
    $strategy = risk_target_treatment_normalize($strategy);

    $base = [
        'strategy' => $strategy,
        'allow_controls' => false,
        'allow_target_li' => false,
        'force_target_li' => null,
        'scoring_mode' => RISK_TREATMENT_SCORING_FROZEN,
        'require_transfer_party' => false,
        'require_justification' => false,
        'read_only' => true,
        'show_controls_tab' => false,
        'show_target_li' => false,
        'show_transfer_party' => false,
        'banner_key' => '',
    ];

    switch ($strategy) {
        case RISK_TREATMENT_MITIGATE:
            return array_merge($base, [
                'allow_controls' => true,
                'allow_target_li' => true,
                'scoring_mode' => RISK_TREATMENT_SCORING_INHERIT,
                'read_only' => false,
                'show_controls_tab' => true,
                'show_target_li' => true,
            ]);

        case RISK_TREATMENT_AVOID:
            return array_merge($base, [
                'force_target_li' => [RISK_TARGET_AVOID_LI_LEVEL, RISK_TARGET_AVOID_LI_LEVEL],
                'scoring_mode' => RISK_TREATMENT_SCORING_FORCED_MIN,
                'banner_key' => 'treatment_avoid_banner',
            ]);

        case RISK_TREATMENT_TRANSFER:
            return array_merge($base, [
                'require_transfer_party' => true,
                'scoring_mode' => RISK_TREATMENT_SCORING_FROZEN,
                'show_transfer_party' => true,
                'banner_key' => 'treatment_transfer_banner',
            ]);

        case RISK_TREATMENT_ACCEPT:
            return array_merge($base, [
                'require_justification' => true,
                'scoring_mode' => RISK_TREATMENT_SCORING_FROZEN,
                'banner_key' => 'treatment_accept_banner',
            ]);

        default:
            return $base;
    }
}

/**
 * UI capability payload (embedded in HTML or returned via API).
 *
 * @return array<string, mixed>
 */
function risk_treatment_ui_capabilities(string $strategy): array
{
    $behavior = risk_treatment_get_behavior($strategy);
    global $lang;

    $banners = [
        'treatment_avoid_banner' => $lang['TreatmentAvoidBanner'] ?? 'Risk eliminated — target set to minimum.',
        'treatment_transfer_banner' => $lang['TreatmentTransferBanner'] ?? 'Risk transferred — controls and target scoring frozen.',
        'treatment_accept_banner' => $lang['TreatmentAcceptBanner'] ?? 'Risk accepted — treatment fields are read-only.',
    ];

    return [
        'strategy' => $behavior['strategy'],
        'show_controls_tab' => (bool) $behavior['show_controls_tab'],
        'show_target_li' => (bool) $behavior['show_target_li'],
        'show_transfer_party' => (bool) $behavior['show_transfer_party'],
        'read_only' => (bool) $behavior['read_only'],
        'allow_controls' => (bool) $behavior['allow_controls'],
        'allow_target_li' => (bool) $behavior['allow_target_li'],
        'banner' => isset($banners[$behavior['banner_key']]) ? $banners[$behavior['banner_key']] : '',
    ];
}

/**
 * Whether strategy permits persisting target from CE pipeline.
 */
function risk_treatment_allows_ce_target_persist(int $internal_risk_id): bool
{
    $behavior = risk_treatment_get_behavior(risk_treatment_get_strategy($internal_risk_id));

    return $behavior['scoring_mode'] === RISK_TREATMENT_SCORING_INHERIT;
}

/**
 * Whether get_risk_scores should use full CE target compute for this risk.
 */
function risk_treatment_uses_ce_target_compute(int $internal_risk_id): bool
{
    $behavior = risk_treatment_get_behavior(risk_treatment_get_strategy($internal_risk_id));

    return $behavior['scoring_mode'] === RISK_TREATMENT_SCORING_INHERIT;
}

/**
 * Build forced-min target leg for avoid strategy.
 *
 * @return array<string, mixed>|false
 */
function risk_treatment_build_forced_min_target_leg(int $internal_risk_id)
{
    $behavior = risk_treatment_get_behavior(risk_treatment_get_strategy($internal_risk_id));
    $forced = $behavior['force_target_li'];
    if (!is_array($forced) || count($forced) < 2) {
        return false;
    }

    $l = max(1, min(5, (int) $forced[0]));
    $i = max(1, min(5, (int) $forced[1]));

    if (!function_exists('ce_build_leg')) {
        require_once realpath(__DIR__ . '/ce_layered_3d_matrix.php');
    }
    if (function_exists('ce_normalized_linear_enabled') && ce_normalized_linear_enabled() && function_exists('ce_norm_build_leg')) {
        $leg = ce_norm_build_leg($l, $i, 0.0, 0.0, false);
    } else {
        $leg = ce_build_leg($l, $i, 0.0, 0.0, false);
    }

    $leg['source'] = 'strategy_forced_min';
    $leg['score_display'] = (float) ($leg['score'] ?? ($l * $i));

    return $leg;
}

/**
 * Build frozen target leg from stored L/I (accept / transfer strategies).
 *
 * @param array<string, mixed> $row risk_scoring row
 * @param array<string, mixed>|null $current current scores leg
 * @return array<string, mixed>
 */
function risk_treatment_build_frozen_target_leg(int $internal_risk_id, array $row, ?array $current = null): array
{
    $l = null;
    $i = null;
    if (isset($row['target_likelihood']) && $row['target_likelihood'] !== '' && $row['target_likelihood'] !== null) {
        $l = max(1, min(5, (int) $row['target_likelihood']));
    }
    if (isset($row['target_impact']) && $row['target_impact'] !== '' && $row['target_impact'] !== null) {
        $i = max(1, min(5, (int) $row['target_impact']));
    }
    if ($l === null || $i === null) {
        if (is_array($current)) {
            $l = max(1, (int) ($current['L'] ?? 1));
            $i = max(1, (int) ($current['I'] ?? 1));
        } else {
            $l = max(1, (int) ($row['current_likelihood'] ?? 1));
            $i = max(1, (int) ($row['current_impact'] ?? 1));
        }
    }

    if (!function_exists('ce_build_leg')) {
        require_once realpath(__DIR__ . '/ce_layered_3d_matrix.php');
    }
    $use_norm = function_exists('ce_normalized_linear_enabled') && ce_normalized_linear_enabled();
    if ($use_norm && function_exists('ce_norm_build_leg')) {
        $leg = ce_norm_build_leg($l, $i, 0.0, 0.0, false);
    } else {
        $leg = ce_build_leg($l, $i, 0.0, 0.0, false);
    }

    $target_col = function_exists('ce_target_risk_column') ? ce_target_risk_column() : 'target_risk';
    $stored_score = 0.0;
    if (isset($row[$target_col]) && $row[$target_col] !== '' && $row[$target_col] !== null) {
        $stored_score = (float) $row[$target_col];
    } elseif (isset($row['target_risk_stored'])) {
        $stored_score = (float) $row['target_risk_stored'];
    }

    if ($stored_score > 0) {
        $leg['score'] = $stored_score;
        $leg['score_display'] = $stored_score;
    } else {
        $leg['score_display'] = (float) ($leg['score'] ?? ($l * $i));
    }

    $leg['source'] = !empty($row['manual_override_target']) ? 'manual_override_target' : 'strategy_frozen';

    return $leg;
}

/**
 * Centralized validation by strategy.
 *
 * @return array{valid: bool, errors: string[]}
 */
function risk_treatment_validate_by_strategy(
    string $strategy,
    array $payload,
    int $display_risk_id,
    int $internal_risk_id,
    int $mitigation_id = 0,
    string $context = 'full'
): array {
    $strategy = risk_target_treatment_normalize($strategy);
    $behavior = risk_treatment_get_behavior($strategy);
    global $lang;

    $errors = [];
    $justification = trim((string) ($payload['treatment_justification'] ?? ''));
    $transfer_party = trim((string) ($payload['treatment_transfer_party'] ?? ''));
    $adjust_reason = trim((string) ($payload['target_risk_adjustment_reason'] ?? ''));
    $evidence = trim((string) ($payload['target_risk_adjustment_evidence'] ?? $payload['treatment_evidence'] ?? ''));

    if ($behavior['require_justification'] && $justification === '') {
        $errors[] = $lang['TreatmentAcceptJustificationRequired']
            ?? 'Justification is required when treatment strategy is Accept.';
    }

    if ($behavior['require_transfer_party'] && $transfer_party === '') {
        $errors[] = $lang['TreatmentTransferPartyRequired']
            ?? 'External party / vendor is required when treatment strategy is Transfer.';
    }

    $new_l = null;
    $new_i = null;
    if (array_key_exists('target_likelihood', $payload) && array_key_exists('target_impact', $payload)) {
        $new_l = max(1, min(5, (int) $payload['target_likelihood']));
        $new_i = max(1, min(5, (int) $payload['target_impact']));
    }

    $snap = risk_target_fetch_li_snapshot($internal_risk_id);
    $lia_changed = $new_l !== null && $new_i !== null
        && ($snap['target_l'] === null || $snap['target_i'] === null || $new_l !== $snap['target_l'] || $new_i !== $snap['target_i']);

    if (!$behavior['allow_target_li'] && $lia_changed) {
        $errors[] = $lang['TreatmentStrategyBlocksTargetLi']
            ?? 'Target likelihood/impact cannot be changed for the selected treatment strategy.';
    }

    if ($behavior['allow_target_li'] && $lia_changed && $adjust_reason === '' && $context !== 'strategy') {
        $errors[] = $lang['TargetRiskAdjustmentReasonRequired']
            ?? 'Reason is required when changing target likelihood or impact.';
    }

    if ($behavior['allow_target_li'] && $new_l !== null && $new_i !== null) {
        $li_check = risk_target_validate_li_change($internal_risk_id, $new_l, $new_i, $strategy);
        if ($li_check !== true) {
            $errors[] = $li_check;
        }
    }

    if ($strategy === RISK_TREATMENT_MITIGATE && $errors === [] && !$lia_changed && $context !== 'strategy') {
        $has_reduction = false;
        if ($new_l !== null && $new_i !== null && $snap['current_l'] !== null && $snap['current_i'] !== null) {
            $has_reduction = ($new_l * $new_i) < ($snap['current_l'] * $snap['current_i']);
        } elseif ($snap['target_l'] !== null && $snap['target_i'] !== null && $snap['current_l'] !== null && $snap['current_i'] !== null) {
            $has_reduction = ($snap['target_l'] * $snap['target_i']) < ($snap['current_l'] * $snap['current_i']);
        }
        $control_count = risk_target_count_planned_controls($display_risk_id, $mitigation_id);
        if (!$has_reduction && $control_count === 0) {
            $errors[] = $lang['TreatmentMitigateRequiresControlOrReduction']
                ?? 'Mitigate strategy requires at least one target control or a target risk reduction below current.';
        }
    }

    if ($behavior['allow_target_li'] && $lia_changed && $evidence === '' && $strategy === RISK_TREATMENT_MITIGATE) {
        $errors[] = $lang['TargetRiskEvidenceRequired']
            ?? 'Evidence is required when manually changing target likelihood or impact.';
    }

    if (!$behavior['allow_controls'] && $context === 'controls') {
        $errors[] = $lang['TreatmentStrategyBlocksControls']
            ?? 'Controls can only be edited when treatment strategy is Mitigate.';
    }

    if ($strategy === RISK_TREATMENT_ACCEPT && $context !== 'strategy') {
        $has_controls_post = !empty($payload['ce_planned']) || !empty($payload['mitigation_controls']);
        if ($has_controls_post || $lia_changed) {
            $errors[] = $lang['TreatmentAcceptNoChanges']
                ?? 'Accept strategy does not allow control or target L/I changes.';
        }
    }

    return ['valid' => $errors === [], 'errors' => $errors];
}

/**
 * Apply strategy migration side effects when strategy changes.
 */
function risk_treatment_apply_strategy_migration(
    int $internal_risk_id,
    string $new_strategy,
    string $old_strategy
): void {
    $new_strategy = risk_target_treatment_normalize($new_strategy);
    $old_strategy = risk_target_treatment_normalize($old_strategy);
    if ($internal_risk_id <= 0 || $new_strategy === $old_strategy) {
        return;
    }

    risk_target_audit_log(
        $internal_risk_id,
        'treatment_strategy',
        $old_strategy,
        $new_strategy,
        'Treatment strategy changed',
        ''
    );

    if (!function_exists('audit_log_treatment_event')) {
        require_once realpath(__DIR__ . '/risk_treatment_audit.php');
    }
    audit_log_treatment_event($internal_risk_id, TREATMENT_AUDIT_STRATEGY_CHANGE, [
        'old' => ['strategy' => $old_strategy],
        'new' => ['strategy' => $new_strategy],
        'reason' => 'Treatment strategy migration',
    ]);

    if (!function_exists('ce_cache_invalidate_by_risk')) {
        require_once realpath(__DIR__ . '/ce_event_state_cache.php');
    }
    ce_cache_invalidate_by_risk(risk_get_display_id((int) $internal_risk_id));

    switch ($new_strategy) {
        case RISK_TREATMENT_AVOID:
            risk_treatment_apply_avoid_effects($internal_risk_id);
            break;

        case RISK_TREATMENT_ACCEPT:
            risk_treatment_apply_accept_effects($internal_risk_id);
            break;

        case RISK_TREATMENT_TRANSFER:
            risk_treatment_apply_transfer_effects($internal_risk_id);
            break;

        case RISK_TREATMENT_MITIGATE:
        default:
            break;
    }
}

function risk_treatment_apply_avoid_effects(int $internal_risk_id): void
{
    if (!function_exists('risk_target_persist_li_to_scoring')) {
        return;
    }

    $new_l = RISK_TARGET_AVOID_LI_LEVEL;
    $new_i = RISK_TARGET_AVOID_LI_LEVEL;
    $snap = risk_target_fetch_li_snapshot($internal_risk_id);
    if ($snap['target_l'] === $new_l && $snap['target_i'] === $new_i) {
        return;
    }

    risk_target_persist_li_to_scoring($internal_risk_id, $new_l, $new_i);
    if (!function_exists('audit_log_treatment_event')) {
        require_once realpath(__DIR__ . '/risk_treatment_audit.php');
    }
    audit_log_treatment_event($internal_risk_id, TREATMENT_AUDIT_FORCED_AVOID_LI, [
        'old' => ['L' => $snap['target_l'], 'I' => $snap['target_i']],
        'new' => ['L' => $new_l, 'I' => $new_i],
        'reason' => 'Avoid strategy forced minimum target L/I',
    ]);
    risk_target_audit_log(
        $internal_risk_id,
        'target_likelihood',
        $snap['target_l'] !== null ? (string) $snap['target_l'] : null,
        (string) $new_l,
        'Treatment strategy: Avoid (forced minimum target L/I)',
        ''
    );
    risk_target_audit_log(
        $internal_risk_id,
        'target_impact',
        $snap['target_i'] !== null ? (string) $snap['target_i'] : null,
        (string) $new_i,
        'Treatment strategy: Avoid (forced minimum target L/I)',
        ''
    );
}

function risk_treatment_apply_accept_effects(int $internal_risk_id): void
{
    if (!function_exists('strategy_guard_clear_planned_controls')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
    }
    strategy_guard_clear_planned_controls(
        $internal_risk_id,
        'Removed planned controls due to strategy change → accept'
    );

    if (function_exists('ce_cache_mark_dirty')) {
        require_once realpath(__DIR__ . '/ce_event_state_cache.php');
        ce_cache_mark_dirty(risk_get_display_id((int) $internal_risk_id));
    }
}

function risk_treatment_apply_transfer_effects(int $internal_risk_id): void
{
    if (!function_exists('strategy_guard_clear_planned_controls')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
    }
    strategy_guard_clear_planned_controls(
        $internal_risk_id,
        'Removed planned controls due to strategy change → transfer'
    );

    if (function_exists('ce_cache_mark_dirty')) {
        require_once realpath(__DIR__ . '/ce_event_state_cache.php');
        ce_cache_mark_dirty(risk_get_display_id((int) $internal_risk_id));
    }
}

/**
 * Persist treatment_status on mitigations.
 */
function risk_treatment_persist_status(int $internal_risk_id, string $status): void
{
    if ($internal_risk_id <= 0 || !risk_treatment_status_schema_ready()) {
        return;
    }

    $status = risk_treatment_normalize_status($status);
    $db = db_open();
    $stmt = $db->prepare('UPDATE mitigations SET treatment_status = :status WHERE risk_id = :risk_id');
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

/**
 * Infer treatment_status from current mitigation state.
 */
function risk_treatment_infer_status(int $internal_risk_id, int $mitigation_id = 0): string
{
    if ($internal_risk_id <= 0) {
        return RISK_TREATMENT_STATUS_DRAFT;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(*) FROM mitigation_accept_users WHERE risk_id = :rid');
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() > 0) {
        db_close($db);

        return RISK_TREATMENT_STATUS_COMPLETED;
    }
    db_close($db);

    $display_id = risk_get_display_id((int) $internal_risk_id);
    if (risk_target_count_planned_controls($display_id, $mitigation_id) > 0) {
        return RISK_TREATMENT_STATUS_PLANNED;
    }

    $snap = risk_target_fetch_li_snapshot($internal_risk_id);
    if ($snap['target_l'] !== null && $snap['target_i'] !== null) {
        return RISK_TREATMENT_STATUS_PLANNED;
    }

    return RISK_TREATMENT_STATUS_DRAFT;
}

/**
 * @return array<string, string>
 */
function risk_treatment_status_labels(): array
{
    global $lang;

    return [
        RISK_TREATMENT_STATUS_DRAFT => $lang['TreatmentStatusDraft'] ?? 'Draft',
        RISK_TREATMENT_STATUS_PLANNED => $lang['TreatmentStatusPlanned'] ?? 'Planned',
        RISK_TREATMENT_STATUS_IN_PROGRESS => $lang['TreatmentStatusInProgress'] ?? 'In progress',
        RISK_TREATMENT_STATUS_COMPLETED => $lang['TreatmentStatusCompleted'] ?? 'Completed',
        RISK_TREATMENT_STATUS_CANCELLED => $lang['TreatmentStatusCancelled'] ?? 'Cancelled',
    ];
}
