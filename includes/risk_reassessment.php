<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk reassessment — update current likelihood/impact for LI_BASED risks only.
 *
 * Controls reduce target risk; reassessment updates current reality.
 */

function risk_reassessment_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    if (!function_exists('ce_field_exists_in_table_compute')) {
        if (file_exists(__DIR__ . '/functions.php')) {
            require_once __DIR__ . '/functions.php';
        }
    }

    if (function_exists('ce_field_exists_in_table_compute')) {
        $ready = (bool) ce_field_exists_in_table_compute('id', 'risk_reassessments');
    } elseif (function_exists('table_exists')) {
        $ready = (bool) table_exists('risk_reassessments');
    } else {
        $ready = false;
    }

    return $ready;
}

function risk_reassessment_ui_enabled(int $internal_risk_id): bool
{
    return risk_current_li_edit_enabled($internal_risk_id);
}

/**
 * Whether the mitigation header should show the "Re-assess Risk" action.
 */
function risk_view_show_reassess_risk_button(int $internal_risk_id, bool $is_target_risk_view = false): bool
{
    if ($is_target_risk_view || $internal_risk_id <= 0) {
        return false;
    }
    if (!risk_reassessment_ui_enabled($internal_risk_id)) {
        return false;
    }
    if (isset($_GET['tab']) && (string) $_GET['tab'] === 'target_risk') {
        return false;
    }
    if (function_exists('ce_active_tab_get') && ce_active_tab_get() === 'target_risk') {
        return false;
    }

    return true;
}

/**
 * Whether current L/I can be edited inline on the mitigation risk card.
 */
function risk_current_li_edit_enabled(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0) {
        return false;
    }
    if (!function_exists('risk_get_calculation_method')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }

    $method = risk_get_calculation_method($internal_risk_id);

    return in_array($method, [RISK_CALC_METHOD_LI_BASED, RISK_CALC_METHOD_CE_BASED], true);
}

/**
 * @return array{current_l: ?int, current_i: ?int}
 */
function risk_current_fetch_li_snapshot(int $internal_risk_id): array
{
    $snap = ['current_l' => null, 'current_i' => null];
    if ($internal_risk_id <= 0) {
        return $snap;
    }

    $db = db_open();
    $extra = '';
    if (function_exists('field_exists_in_table') && field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $extra = ', manual_override_current';
    }
    $stmt = $db->prepare('
        SELECT current_likelihood, current_impact' . $extra . '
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

    foreach (['current_l' => 'current_likelihood', 'current_i' => 'current_impact'] as $k => $col) {
        if (isset($row[$col]) && $row[$col] !== '' && $row[$col] !== null) {
            $snap[$k] = (int) $row[$col];
        }
    }

    $manual_current = !empty($row['manual_override_current']);

    if ($snap['current_l'] === null || $snap['current_i'] === null) {
        if (!$manual_current) {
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
            }
        }
    }

    return $snap;
}

/**
 * Persist manual current L/I to risk_scoring (CE_BASED and LI_BASED).
 */
function risk_current_persist_li_to_scoring(int $internal_risk_id, int $new_l, int $new_i): bool
{
    if ($internal_risk_id <= 0) {
        return false;
    }
    if (!function_exists('field_exists_in_table')
        || !field_exists_in_table('current_likelihood', 'risk_scoring')
        || !field_exists_in_table('current_impact', 'risk_scoring')) {
        return false;
    }

    $new_l = max(1, min(5, $new_l));
    $new_i = max(1, min(5, $new_i));

    if (!function_exists('risk_fetch_scoring_row_for_li')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }
    if (!function_exists('risk_mode_scores_from_legs')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }

    $row = risk_fetch_scoring_row_for_li($internal_risk_id);
    if (!is_array($row)) {
        return false;
    }

    $classic_l = max(1, min(5, (int) ($row['CLASSIC_likelihood'] ?? 1)));
    $classic_i = max(1, min(5, (int) ($row['CLASSIC_impact'] ?? 1)));
    $tgt_l = max(1, min(5, (int) ($row['target_likelihood'] ?? $new_l)));
    $tgt_i = max(1, min(5, (int) ($row['target_impact'] ?? $new_i)));

    if (($row['target_likelihood'] ?? '') === '' || ($row['target_impact'] ?? '') === '') {
        if (function_exists('get_risk_scores_by_internal_id')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
            $scores = get_risk_scores_by_internal_id($internal_risk_id);
            if ($scores !== false && is_array($scores)) {
                $tgt_l = max(1, min(5, (int) ($scores['target']['L'] ?? $tgt_l)));
                $tgt_i = max(1, min(5, (int) ($scores['target']['I'] ?? $tgt_i)));
            }
        }
    }

    $current_score = risk_mode_score_from_legs($new_l, $new_i);
    // FIX C-03: use reassessed L/I, not CLASSIC baseline

    $sets = [
        'current_likelihood = :current_likelihood',
        'current_impact = :current_impact',
        'current_risk = :current_risk',
    ];

    if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $sets[] = 'manual_override_current = 1';
    }

    $assessed_by = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;
    $now = date('Y-m-d H:i:s');
    if (field_exists_in_table('current_assessed_by', 'risk_scoring')) {
        $sets[] = 'current_assessed_by = :current_assessed_by';
    }
    if (field_exists_in_table('current_assessed_at', 'risk_scoring')) {
        $sets[] = 'current_assessed_at = :current_assessed_at';
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id');
    $stmt->bindValue(':current_likelihood', $new_l, PDO::PARAM_INT);
    $stmt->bindValue(':current_impact', $new_i, PDO::PARAM_INT);
    $stmt->bindValue(':current_risk', $current_score, PDO::PARAM_STR);
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    if (field_exists_in_table('current_assessed_by', 'risk_scoring')) {
        if ($assessed_by === null) {
            $stmt->bindValue(':current_assessed_by', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':current_assessed_by', $assessed_by, PDO::PARAM_INT);
        }
    }
    if (field_exists_in_table('current_assessed_at', 'risk_scoring')) {
        $stmt->bindValue(':current_assessed_at', $now, PDO::PARAM_STR);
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
    }

    if ($ok && function_exists('add_current_risk_scoring_history')) {
        add_current_risk_scoring_history($internal_risk_id, (float) $current_score);
    }

    if ($ok && function_exists('risk_calculation_refresh_after_li_update')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
        risk_calculation_refresh_after_li_update(risk_get_display_id((int) $internal_risk_id));
    }

    return (bool) $ok;
}

/**
 * Apply reassessment from mitigation-save POST when current L/I changed (LI_BASED only).
 *
 * @return true|string
 */
function risk_apply_reassessment_from_post(int $internal_risk_id, array $post)
{
    if ($internal_risk_id <= 0) {
        return true;
    }
    if (!risk_current_li_edit_enabled($internal_risk_id)) {
        return true;
    }

    if (!array_key_exists('current_likelihood', $post) || !array_key_exists('current_impact', $post)) {
        return true;
    }

    $new_likelihood = max(1, min(5, (int) $post['current_likelihood']));
    $new_impact = max(1, min(5, (int) $post['current_impact']));

    $snap = risk_current_fetch_li_snapshot($internal_risk_id);
    $old_likelihood = $snap['current_l'];
    $old_impact = $snap['current_i'];

    if ($old_likelihood === $new_likelihood && $old_impact === $new_impact) {
        return true;
    }

    $reason = trim((string) ($post['reassessment_reason'] ?? ''));
    if ($reason === '') {
        return 'Reassessment reason is required when changing current likelihood or impact.';
    }

    if (!function_exists('risk_calculation_method_is_li_based')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }

    if (risk_calculation_method_is_li_based($internal_risk_id)) {
        return risk_reassess($internal_risk_id, $new_likelihood, $new_impact, $reason);
    }

    if (!risk_current_persist_li_to_scoring($internal_risk_id, $new_likelihood, $new_impact)) {
        return 'Unable to save current likelihood and impact.';
    }

    if (function_exists('risk_reassessment_schema_ready') && risk_reassessment_schema_ready()) {
        $db = db_open();
        $created_by = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;
        $log_stmt = $db->prepare('
            INSERT INTO risk_reassessments
                (risk_id, old_likelihood, old_impact, new_likelihood, new_impact, reason, created_by)
            VALUES
                (:risk_id, :old_likelihood, :old_impact, :new_likelihood, :new_impact, :reason, :created_by)
        ');
        $log_stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $log_stmt->bindValue(':old_likelihood', $old_likelihood, $old_likelihood === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $log_stmt->bindValue(':old_impact', $old_impact, $old_impact === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $log_stmt->bindValue(':new_likelihood', $new_likelihood, PDO::PARAM_INT);
        $log_stmt->bindValue(':new_impact', $new_impact, PDO::PARAM_INT);
        $log_stmt->bindValue(':reason', $reason, PDO::PARAM_STR);
        $log_stmt->bindValue(':created_by', $created_by, $created_by === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $log_stmt->execute();
        db_close($db);
    }

    if (function_exists('write_log')) {
        $display_id = risk_get_display_id((int) $internal_risk_id);
        $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        $message = 'Current risk reassessed:' . "\n"
            . 'Likelihood: ' . ($old_likelihood !== null ? (string) $old_likelihood : '—') . ' → ' . $new_likelihood . "\n"
            . 'Impact: ' . ($old_impact !== null ? (string) $old_impact : '—') . ' → ' . $new_impact . "\n"
            . 'Reason: ' . $reason;
        write_log($display_id, $uid, $message);
    }

    return true;
}

/**
 * Apply target L/I adjustment from target-risk save POST (LI_BASED and CE_BASED).
 *
 * @return true|string
 */
function risk_apply_target_li_adjustment_from_post(int $internal_risk_id, array $post)
{
    if ($internal_risk_id <= 0) {
        return true;
    }
    if (!function_exists('risk_target_li_edit_enabled')) {
        require_once realpath(__DIR__ . '/risk_target_treatment.php');
    }
    if (!risk_target_li_edit_enabled($internal_risk_id)) {
        return true;
    }

    if (!array_key_exists('target_likelihood', $post) || !array_key_exists('target_impact', $post)) {
        return true;
    }

    if (!function_exists('risk_target_treatment_normalize')) {
        require_once realpath(__DIR__ . '/risk_target_treatment.php');
    }

    $strategy = risk_target_treatment_normalize($post['treatment_strategy'] ?? RISK_TREATMENT_MITIGATE);
    if ($strategy === RISK_TREATMENT_AVOID) {
        return true;
    }

    $new_likelihood = max(1, min(5, (int) $post['target_likelihood']));
    $new_impact = max(1, min(5, (int) $post['target_impact']));

    if (!function_exists('strategy_guard_before_target_li_write')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
    }
    $li_guard = strategy_guard_before_target_li_write($internal_risk_id, $new_likelihood, $new_impact);
    if (!$li_guard['allowed']) {
        return $li_guard['error'] ?? 'Target L/I change blocked by treatment strategy.';
    }
    if ($li_guard['forced_l'] !== null && $li_guard['forced_i'] !== null) {
        $new_likelihood = (int) $li_guard['forced_l'];
        $new_impact = (int) $li_guard['forced_i'];
    }

    $snap = risk_target_fetch_li_snapshot($internal_risk_id);
    $old_likelihood = $snap['target_l'];
    $old_impact = $snap['target_i'];

    if ($old_likelihood === $new_likelihood && $old_impact === $new_impact) {
        return true;
    }

    $reason = trim((string) ($post['target_risk_adjustment_reason'] ?? ''));
    if ($reason === '') {
        return 'Adjustment reason is required when changing target likelihood or impact.';
    }

    $evidence = trim((string) ($post['target_risk_adjustment_evidence'] ?? $post['treatment_evidence'] ?? ''));

    $li_check = risk_target_validate_li_change($internal_risk_id, $new_likelihood, $new_impact, $strategy);
    if ($li_check !== true) {
        return $li_check;
    }

    if (!function_exists('risk_target_persist_li_to_scoring')) {
        require_once realpath(__DIR__ . '/risk_target_treatment.php');
    }
    if (!risk_target_persist_li_to_scoring($internal_risk_id, $new_likelihood, $new_impact)) {
        return 'Unable to save target likelihood and impact.';
    }

    if (function_exists('risk_calculation_refresh_after_li_update')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
        risk_calculation_refresh_after_li_update(risk_get_display_id((int) $internal_risk_id));
    }

    if ($old_likelihood !== $new_likelihood) {
        risk_target_audit_log(
            $internal_risk_id,
            'target_likelihood',
            $old_likelihood !== null ? (string) $old_likelihood : null,
            (string) $new_likelihood,
            $reason,
            $evidence
        );
    }
    if ($old_impact !== $new_impact) {
        risk_target_audit_log(
            $internal_risk_id,
            'target_impact',
            $old_impact !== null ? (string) $old_impact : null,
            (string) $new_impact,
            $reason,
            $evidence
        );
    }

    if (function_exists('write_log')) {
        $display_id = risk_get_display_id((int) $internal_risk_id);
        $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        $message = 'Target risk adjusted:' . "\n"
            . 'Likelihood: ' . ($old_likelihood !== null ? (string) $old_likelihood : '—') . ' → ' . $new_likelihood . "\n"
            . 'Impact: ' . ($old_impact !== null ? (string) $old_impact : '—') . ' → ' . $new_impact . "\n"
            . 'Reason: ' . $reason;
        if ($evidence !== '') {
            $message .= "\nEvidence: " . $evidence;
        }
        write_log($display_id, $uid, $message);
    }

    return true;
}

/**
 * @return true|string True on success, error message on failure.
 */
function risk_reassess(int $risk_id, int $likelihood, int $impact, string $reason)
{
    $internal = (int) $risk_id;
    if ($internal <= 0) {
        return 'Invalid risk id.';
    }

    if (!function_exists('risk_calculation_method_is_li_based')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }
    if (!risk_calculation_method_is_li_based($internal)) {
        return 'Risk reassessment is only available for likelihood/impact-based risks.';
    }

    $reason = trim($reason);
    if ($reason === '') {
        return 'Reassessment reason is required.';
    }

    $likelihood = max(1, min(5, $likelihood));
    $impact = max(1, min(5, $impact));

    if (!risk_reassessment_schema_ready()) {
        return 'Risk reassessment is not available (database upgrade required).';
    }

    $db = db_open();
    $stmt = $db->prepare('
        SELECT current_likelihood, current_impact
        FROM risk_scoring
        WHERE id = :id
        LIMIT 1
    ');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        db_close($db);

        return 'Risk scoring record not found.';
    }

    $old_likelihood = isset($row['current_likelihood']) ? (int) $row['current_likelihood'] : null;
    $old_impact = isset($row['current_impact']) ? (int) $row['current_impact'] : null;
    $created_by = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;

    $log_stmt = $db->prepare('
        INSERT INTO risk_reassessments
            (risk_id, old_likelihood, old_impact, new_likelihood, new_impact, reason, created_by)
        VALUES
            (:risk_id, :old_likelihood, :old_impact, :new_likelihood, :new_impact, :reason, :created_by)
    ');
    $log_stmt->bindValue(':risk_id', $internal, PDO::PARAM_INT);
    $log_stmt->bindValue(':old_likelihood', $old_likelihood, $old_likelihood === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $log_stmt->bindValue(':old_impact', $old_impact, $old_impact === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $log_stmt->bindValue(':new_likelihood', $likelihood, PDO::PARAM_INT);
    $log_stmt->bindValue(':new_impact', $impact, PDO::PARAM_INT);
    $log_stmt->bindValue(':reason', $reason, PDO::PARAM_STR);
    $log_stmt->bindValue(':created_by', $created_by, $created_by === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    if (!$log_stmt->execute()) {
        db_close($db);

        return 'Failed to record risk reassessment.';
    }

    $set_parts = [
        'current_likelihood = :current_likelihood',
        'current_impact = :current_impact',
    ];
    if (function_exists('field_exists_in_table') && field_exists_in_table('current_assessed_by', 'risk_scoring')) {
        $set_parts[] = 'current_assessed_by = :current_assessed_by';
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('current_assessed_at', 'risk_scoring')) {
        $set_parts[] = 'current_assessed_at = :current_assessed_at';
    }

    $update_stmt = $db->prepare('UPDATE risk_scoring SET ' . implode(', ', $set_parts) . ' WHERE id = :id');
    $update_stmt->bindValue(':current_likelihood', $likelihood, PDO::PARAM_INT);
    $update_stmt->bindValue(':current_impact', $impact, PDO::PARAM_INT);
    if (in_array('current_assessed_by = :current_assessed_by', $set_parts, true)) {
        $update_stmt->bindValue(':current_assessed_by', $created_by, $created_by === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    }
    if (in_array('current_assessed_at = :current_assessed_at', $set_parts, true)) {
        $update_stmt->bindValue(':current_assessed_at', date('Y-m-d H:i:s'), PDO::PARAM_STR);
    }
    $update_stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    if (!$update_stmt->execute()) {
        db_close($db);

        return 'Failed to update current likelihood and impact.';
    }
    db_close($db);

    if (function_exists('risk_li_audit_log_write')) {
        require_once realpath(__DIR__ . '/risk_li_audit.php');
        risk_li_audit_log_write(
            $internal,
            $old_likelihood,
            $old_impact,
            $likelihood,
            $impact,
            $created_by
        );
    }

    if (function_exists('risk_li_reconcile_stored_scores')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }
    if (function_exists('risk_calculation_refresh_after_li_update')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
        risk_calculation_refresh_after_li_update(risk_get_display_id((int) $internal));
    }

    if (function_exists('write_log')) {
        $display_id = risk_get_display_id((int) $internal);
        $message = 'Risk reassessed:' . "\n"
            . 'Likelihood: ' . ($old_likelihood !== null ? (string) $old_likelihood : '—') . ' → ' . $likelihood . "\n"
            . 'Impact: ' . ($old_impact !== null ? (string) $old_impact : '—') . ' → ' . $impact . "\n"
            . 'Reason: ' . $reason;
        write_log($display_id, $created_by ?? 0, $message);
    }

    if (function_exists('risk_version_submit_sync_from_live')) {
        require_once realpath(__DIR__ . '/risk_version_submit.php');
        risk_version_submit_sync_from_live($internal, (int) ($created_by ?? 0), 'Risk reassessed');
    }

    return true;
}

/**
 * Emit reassessment modal once per page (LI_BASED risks).
 */
function risk_reassessment_emit_modal_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    global $lang, $escaper;

    $title = $lang['ReassessRisk'] ?? 'Re-assess Risk';
    $likelihood_label = $lang['CurrentLikelihood'] ?? 'Current Likelihood';
    $impact_label = $lang['CurrentImpact'] ?? 'Current Impact';
    $reason_label = $lang['ReassessmentReason'] ?? 'Reassessment reason';
    $save_label = $lang['Save'] ?? 'Save';
    $cancel_label = $lang['Cancel'] ?? 'Cancel';

    echo "
        <div class='modal fade' id='riskReassessmentModal' tabindex='-1' aria-labelledby='riskReassessmentModalLabel' aria-hidden='true'>
            <div class='modal-dialog'>
                <div class='modal-content'>
                    <div class='modal-header'>
                        <h5 class='modal-title' id='riskReassessmentModalLabel'>" . $escaper->escapeHtml($title) . "</h5>
                        <button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='Close'></button>
                    </div>
                    <div class='modal-body'>
                        <div class='mb-3'>
                            <label class='form-label' for='risk-reassess-likelihood'>" . $escaper->escapeHtml($likelihood_label) . "</label>
                            <div id='risk-reassess-likelihood-wrap'>" . create_dropdown('likelihood', null, 'risk_reassess_likelihood', false, false, true) . "</div>
                        </div>
                        <div class='mb-3'>
                            <label class='form-label' for='risk-reassess-impact'>" . $escaper->escapeHtml($impact_label) . "</label>
                            <div id='risk-reassess-impact-wrap'>" . create_dropdown('impact', null, 'risk_reassess_impact', false, false, true) . "</div>
                        </div>
                        <div class='mb-0'>
                            <label class='form-label' for='risk-reassess-reason'>" . $escaper->escapeHtml($reason_label) . " <span class='text-danger'>*</span></label>
                            <textarea class='form-control' id='risk-reassess-reason' name='reassessment_reason' rows='3' required></textarea>
                        </div>
                    </div>
                    <div class='modal-footer'>
                        <button type='button' class='btn btn-primary' data-bs-dismiss='modal'>" . $escaper->escapeHtml($cancel_label) . "</button>
                        <button type='button' class='btn btn-submit' id='risk-reassess-save'>" . $escaper->escapeHtml($save_label) . "</button>
                    </div>
                </div>
            </div>
        </div>
    ";
}
