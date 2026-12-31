<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.4 — Control Enhancement Model (per-risk local + global upgrade with approval).
 *
 * SSOT for per-risk CE remains `risk_control_effectiveness` (not a separate risk_controls table).
 * Control library: `framework_controls`.
 */

const CE_ENHANCEMENT_SCOPE_LOCAL = 'local';
const CE_ENHANCEMENT_SCOPE_GLOBAL = 'global';

const CE_UPGRADE_STATUS_PENDING = 'pending';
const CE_UPGRADE_STATUS_APPROVED = 'approved';
const CE_UPGRADE_STATUS_REJECTED = 'rejected';

function ce_enhancement_tables_ready(): bool
{
    return function_exists('table_exists')
        && table_exists('control_global_effectiveness')
        && table_exists('control_upgrade_requests');
}

function ce_enhancement_normalize_scope(string $scope): string
{
    return $scope === CE_ENHANCEMENT_SCOPE_GLOBAL ? CE_ENHANCEMENT_SCOPE_GLOBAL : CE_ENHANCEMENT_SCOPE_LOCAL;
}

function ce_enhancement_normalize_fraction($value): float
{
    $v = (float) $value;
    if ($v > 1.0 && $v <= 100.0) {
        $v = $v / 100.0;
    }

    return max(0.0, min(1.0, $v));
}

/**
 * Internal risk IDs using a framework control (mitigation link or CE rows).
 *
 * @return int[]
 */
function ce_enhancement_affected_risk_ids(int $control_id): array
{
    if ($control_id <= 0) {
        return [];
    }

    $ids = [];
    $db = db_open();

    if (table_exists('mitigation_to_controls') && table_exists('mitigations')) {
        $stmt = $db->prepare(
            'SELECT DISTINCT m.risk_id
             FROM mitigation_to_controls mtc
             INNER JOIN mitigations m ON m.id = mtc.mitigation_id
             INNER JOIN framework_controls fc ON fc.id = mtc.control_id AND fc.deleted = 0
             WHERE mtc.control_id = :cid AND m.risk_id > 0'
        );
        $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rid) {
            $id = (int) $rid;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
    }

    if (table_exists('risk_control_effectiveness')) {
        $stmt = $db->prepare(
            "SELECT DISTINCT rce.risk_id FROM risk_control_effectiveness rce
             INNER JOIN risks r ON r.id = rce.risk_id
             WHERE rce.control_id = :cid AND rce.status = 'current' AND rce.risk_id > 0"
        );
        $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rid) {
            $id = (int) $rid;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
    }

    db_close($db);

    return array_values($ids);
}

/**
 * @return array{ce_l: float, ce_i: float, version: int}|null
 */
function ce_enhancement_get_global_ce(int $control_id): ?array
{
    if ($control_id <= 0 || !ce_enhancement_tables_ready()) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT ce_l, ce_i, version FROM control_global_effectiveness WHERE control_id = :cid LIMIT 1'
    );
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    db_close($db);

    if ($row === null) {
        return null;
    }

    return [
        'ce_l' => (float) ($row['ce_l'] ?? 0),
        'ce_i' => (float) ($row['ce_i'] ?? 0),
        'version' => (int) ($row['version'] ?? 1),
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_enhancement_preview_global(
    int $control_id,
    float $new_ce_l,
    float $new_ce_i,
    ?int $source_risk_internal_id = null
): array {
    $new_ce_l = ce_enhancement_normalize_fraction($new_ce_l);
    $new_ce_i = ce_enhancement_normalize_fraction($new_ce_i);
    $risk_ids = ce_enhancement_affected_risk_ids($control_id);
    $global = ce_enhancement_get_global_ce($control_id);
    $old_l = (float) ($global['ce_l'] ?? 0);
    $old_i = (float) ($global['ce_i'] ?? 0);

    if ($source_risk_internal_id > 0 && table_exists('risk_control_effectiveness')) {
        $db = db_open();
        $stmt = $db->prepare(
            "SELECT effectiveness_likelihood, effectiveness_impact
             FROM risk_control_effectiveness
             WHERE risk_id = :rid AND control_id = :cid AND status = 'current'
             LIMIT 1"
        );
        $stmt->bindValue(':rid', $source_risk_internal_id, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $stmt->execute();
        $cur = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        db_close($db);
        if ($cur !== null) {
            $old_l = ce_enhancement_normalize_fraction($cur['effectiveness_likelihood'] ?? 0);
            $old_i = ce_enhancement_normalize_fraction($cur['effectiveness_impact'] ?? 0);
        }
    }

    $control_name = 'Control #' . $control_id;
    if (function_exists('get_framework_control')) {
        $fc = get_framework_control($control_id);
        if (is_array($fc) && !empty($fc['short_name'])) {
            $control_name = (string) $fc['short_name'];
        }
    }

    $delta_l = round(($new_ce_l - $old_l) * 100.0, 1);
    $delta_i = round(($new_ce_i - $old_i) * 100.0, 1);

    return [
        'control_id' => $control_id,
        'control_name' => $control_name,
        'affected_risk_count' => count($risk_ids),
        'affected_risk_ids' => $risk_ids,
        'old_ce_l' => round($old_l * 100.0, 1),
        'old_ce_i' => round($old_i * 100.0, 1),
        'new_ce_l' => round($new_ce_l * 100.0, 1),
        'new_ce_i' => round($new_ce_i * 100.0, 1),
        'delta_ce_l_pct' => $delta_l,
        'delta_ce_i_pct' => $delta_i,
        'requires_approval' => true,
        'scope' => CE_ENHANCEMENT_SCOPE_GLOBAL,
    ];
}

function ce_enhancement_can_approve(): bool
{
    return function_exists('has_permission')
        && (has_permission('admin') || has_permission('risk_governance') || has_permission('accept_mitigation'));
}

function ce_enhancement_pending_for_control(int $control_id): ?array
{
    if ($control_id <= 0 || !ce_enhancement_tables_ready()) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT * FROM control_upgrade_requests
         WHERE control_id = :cid AND status = 'pending'
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    db_close($db);

    return $row !== null ? $row : null;
}

/**
 * @return array<string, mixed>
 */
function ce_enhancement_submit_global_request(
    int $control_id,
    float $new_ce_l,
    float $new_ce_i,
    int $requested_by,
    ?int $source_risk_internal_id = null
): array {
    global $lang;

    if ($control_id <= 0 || $requested_by <= 0) {
        return ['ok' => false, 'error' => 'invalid_params'];
    }
    if (!ce_enhancement_tables_ready()) {
        return ['ok' => false, 'error' => 'table_missing'];
    }

    $pending = ce_enhancement_pending_for_control($control_id);
    if ($pending !== null) {
        return [
            'ok' => false,
            'error' => 'pending_exists',
            'message' => $lang['ControlUpgradePendingExists']
                ?? 'A pending global upgrade request already exists for this control.',
            'request_id' => (int) ($pending['id'] ?? 0),
        ];
    }

    $preview = ce_enhancement_preview_global($control_id, $new_ce_l, $new_ce_i, $source_risk_internal_id);
    $new_ce_l = ce_enhancement_normalize_fraction($new_ce_l);
    $new_ce_i = ce_enhancement_normalize_fraction($new_ce_i);
    $old_l = ce_enhancement_normalize_fraction($preview['old_ce_l'] ?? 0);
    $old_i = ce_enhancement_normalize_fraction($preview['old_ce_i'] ?? 0);

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO control_upgrade_requests
            (control_id, source_risk_id, old_ce_l, old_ce_i, new_ce_l, new_ce_i, status, requested_by, affected_risk_count)
         VALUES
            (:cid, :src, :old_l, :old_i, :new_l, :new_i, :status, :uid, :n)'
    );
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':src', $source_risk_internal_id > 0 ? $source_risk_internal_id : null, PDO::PARAM_INT);
    $stmt->bindValue(':old_l', $old_l);
    $stmt->bindValue(':old_i', $old_i);
    $stmt->bindValue(':new_l', $new_ce_l);
    $stmt->bindValue(':new_i', $new_ce_i);
    $stmt->bindValue(':status', CE_UPGRADE_STATUS_PENDING);
    $stmt->bindValue(':uid', $requested_by, PDO::PARAM_INT);
    $stmt->bindValue(':n', (int) ($preview['affected_risk_count'] ?? 0), PDO::PARAM_INT);
    $stmt->execute();
    $request_id = (int) $db->lastInsertId();
    db_close($db);

    ce_enhancement_write_audit(
        $control_id,
        'global_control_upgrade_requested',
        $preview,
        $requested_by,
        $source_risk_internal_id
    );

    return [
        'ok' => true,
        'request_id' => $request_id,
        'status' => CE_UPGRADE_STATUS_PENDING,
        'preview' => $preview,
        'message' => $lang['ControlUpgradeRequestSubmitted']
            ?? 'Global control upgrade request submitted for approval.',
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_enhancement_approve_request(int $request_id, int $approved_by): array
{
    global $lang;

    if ($request_id <= 0 || $approved_by <= 0) {
        return ['ok' => false, 'error' => 'invalid_params'];
    }
    if (!ce_enhancement_can_approve()) {
        return ['ok' => false, 'error' => 'permission_denied'];
    }
    if (!ce_enhancement_tables_ready()) {
        return ['ok' => false, 'error' => 'table_missing'];
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM control_upgrade_requests WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $request_id, PDO::PARAM_INT);
    $stmt->execute();
    $req = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($req === null || ($req['status'] ?? '') !== CE_UPGRADE_STATUS_PENDING) {
        db_close($db);

        return ['ok' => false, 'error' => 'not_pending'];
    }

    $control_id = (int) ($req['control_id'] ?? 0);
    $new_l = (float) ($req['new_ce_l'] ?? 0);
    $new_i = (float) ($req['new_ce_i'] ?? 0);

    $propagate = ce_enhancement_propagate_global($control_id, $new_l, $new_i);

    $upd = $db->prepare(
        "UPDATE control_upgrade_requests
         SET status = 'approved', approved_by = :uid, approved_at = NOW()
         WHERE id = :id"
    );
    $upd->bindValue(':uid', $approved_by, PDO::PARAM_INT);
    $upd->bindValue(':id', $request_id, PDO::PARAM_INT);
    $upd->execute();
    db_close($db);

    ce_enhancement_write_audit(
        $control_id,
        'global_control_upgrade_approved',
        [
            'request_id' => $request_id,
            'new_ce_l' => round($new_l * 100.0, 1),
            'new_ce_i' => round($new_i * 100.0, 1),
            'affected_risks' => (int) ($propagate['updated_risks'] ?? 0),
        ],
        $approved_by,
        (int) ($req['source_risk_id'] ?? 0)
    );

    return [
        'ok' => true,
        'request_id' => $request_id,
        'propagate' => $propagate,
        'message' => $lang['ControlUpgradeApproved'] ?? 'Global control upgrade approved and applied.',
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_enhancement_reject_request(int $request_id, int $rejected_by, string $reason = ''): array
{
    global $lang;

    if ($request_id <= 0 || $rejected_by <= 0) {
        return ['ok' => false, 'error' => 'invalid_params'];
    }
    if (!ce_enhancement_can_approve()) {
        return ['ok' => false, 'error' => 'permission_denied'];
    }
    if (!ce_enhancement_tables_ready()) {
        return ['ok' => false, 'error' => 'table_missing'];
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM control_upgrade_requests WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $request_id, PDO::PARAM_INT);
    $stmt->execute();
    $req = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($req === null || ($req['status'] ?? '') !== CE_UPGRADE_STATUS_PENDING) {
        db_close($db);

        return ['ok' => false, 'error' => 'not_pending'];
    }

    $upd = $db->prepare(
        "UPDATE control_upgrade_requests
         SET status = 'rejected', approved_by = :uid, approved_at = NOW(), reject_reason = :reason
         WHERE id = :id"
    );
    $upd->bindValue(':uid', $rejected_by, PDO::PARAM_INT);
    $upd->bindValue(':reason', $reason !== '' ? $reason : null);
    $upd->bindValue(':id', $request_id, PDO::PARAM_INT);
    $upd->execute();
    db_close($db);

    $control_id = (int) ($req['control_id'] ?? 0);
    ce_enhancement_write_audit(
        $control_id,
        'global_control_upgrade_rejected',
        ['request_id' => $request_id, 'reason' => $reason],
        $rejected_by,
        (int) ($req['source_risk_id'] ?? 0)
    );

    return [
        'ok' => true,
        'request_id' => $request_id,
        'message' => $lang['ControlUpgradeRejected'] ?? 'Global control upgrade request rejected.',
    ];
}

/**
 * Apply approved CE to all risks using the control (status=current rows).
 *
 * @return array<string, mixed>
 */
function ce_enhancement_propagate_global(int $control_id, float $new_ce_l, float $new_ce_i): array
{
    $new_ce_l = ce_enhancement_normalize_fraction($new_ce_l);
    $new_ce_i = ce_enhancement_normalize_fraction($new_ce_i);
    $risk_ids = ce_enhancement_affected_risk_ids($control_id);
    $updated_rows = 0;

    if (!function_exists('ce_upsert_control_effectiveness')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $seen = [];
    foreach ($risk_ids as $internal_risk_id) {
        if (ce_upsert_control_effectiveness(
            $internal_risk_id,
            $control_id,
            $new_ce_l * 100.0,
            $new_ce_i * 100.0,
            'current',
            $seen
        )) {
            $updated_rows++;
        }
        if (function_exists('persist_risk_scores_from_ce') && function_exists('get_display_risk_id')) {
            persist_risk_scores_from_ce(get_display_risk_id($internal_risk_id));
        }
    }

    if (ce_enhancement_tables_ready()) {
        $db = db_open();
        $stmt = $db->prepare(
            'INSERT INTO control_global_effectiveness (control_id, ce_l, ce_i, version)
             VALUES (:cid, :l, :i, 1)
             ON DUPLICATE KEY UPDATE
                ce_l = VALUES(ce_l),
                ce_i = VALUES(ce_i),
                version = version + 1,
                updated_at = NOW()'
        );
        $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $stmt->bindValue(':l', $new_ce_l);
        $stmt->bindValue(':i', $new_ce_i);
        $stmt->execute();
        db_close($db);
    }

    return [
        'control_id' => $control_id,
        'updated_risks' => $updated_rows,
        'affected_risk_count' => count($risk_ids),
    ];
}

/**
 * @param array<string, mixed> $payload
 */
function ce_enhancement_write_audit(
    int $control_id,
    string $action,
    array $payload,
    int $user_id,
    int $source_risk_internal_id = 0
): void {
    if (!function_exists('write_log')) {
        return;
    }

    $display_risk_id = 0;
    if ($source_risk_internal_id > 0 && function_exists('get_display_risk_id')) {
        $display_risk_id = (int) get_display_risk_id($source_risk_internal_id);
    }

    $msg = $action . ' control_id=' . $control_id . ' ' . json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($display_risk_id > 0) {
        write_log($display_risk_id, $user_id, $msg, 'risk');
    }
    write_log($control_id + 1000, $user_id, $msg, 'control');
}

/**
 * Explain narrative fragment for enhancement context.
 */
function ce_enhancement_explain_line(
    int $control_id,
    string $control_name,
    string $scope,
    float $old_l,
    float $old_i,
    float $new_l,
    float $new_i,
    int $affected_risks = 0
): string {
    global $lang;

    $old_lp = round(ce_enhancement_normalize_fraction($old_l) * 100.0);
    $old_ip = round(ce_enhancement_normalize_fraction($old_i) * 100.0);
    $new_lp = round(ce_enhancement_normalize_fraction($new_l) * 100.0);
    $new_ip = round(ce_enhancement_normalize_fraction($new_i) * 100.0);

    if ($scope === CE_ENHANCEMENT_SCOPE_GLOBAL && $affected_risks > 0) {
        return sprintf(
            $lang['ExplainGlobalControlUpgrade'] ?? '%s globally upgraded (L %d%%→%d%%, I %d%%→%d%%) → impacted %d risks.',
            $control_name,
            $old_lp,
            $new_lp,
            $old_ip,
            $new_ip,
            $affected_risks
        );
    }

    return sprintf(
        $lang['ExplainLocalControlEnhancement'] ?? '%s improved from L %d%%/I %d%% to L %d%%/I %d%% for this risk.',
        $control_name,
        $old_lp,
        $old_ip,
        $new_lp,
        $new_ip
    );
}

/**
 * P6.4 — Scope selector (local default vs global with approval).
 */
function ce_render_enhancement_scope_panel(int $control_id, bool $can_edit = true): void
{
    global $lang, $escaper;

    if (!$can_edit || $control_id <= 0) {
        return;
    }

    $pending = ce_enhancement_tables_ready() ? ce_enhancement_pending_for_control($control_id) : null;
    $local_label = $lang['EnhancementScopeLocal'] ?? 'Only this risk';
    $global_label = $lang['EnhancementScopeGlobal'] ?? 'Apply to all risks (requires approval)';
    $title = $lang['EnhancementApplyChange'] ?? 'Apply change';

    echo "
        <div class='ce-enhancement-scope mt-3 p-2 border rounded bg-light' data-control-id='" . (int) $control_id . "'>
            <strong class='small d-block mb-2'>" . $escaper->escapeHtml($title) . "</strong>
            <div class='form-check'>
                <input class='form-check-input ce-enhancement-scope-radio' type='radio'
                    name='ce_enhancement_scope_" . (int) $control_id . "'
                    id='ce-enh-scope-local-" . (int) $control_id . "'
                    value='local' checked data-control-id='" . (int) $control_id . "' />
                <label class='form-check-label small' for='ce-enh-scope-local-" . (int) $control_id . "'>"
                    . $escaper->escapeHtml($local_label) . "</label>
            </div>
            <div class='form-check'>
                <input class='form-check-input ce-enhancement-scope-radio' type='radio'
                    name='ce_enhancement_scope_" . (int) $control_id . "'
                    id='ce-enh-scope-global-" . (int) $control_id . "'
                    value='global' data-control-id='" . (int) $control_id . "' />
                <label class='form-check-label small' for='ce-enh-scope-global-" . (int) $control_id . "'>"
                    . $escaper->escapeHtml($global_label) . "</label>
            </div>
    ";
    if ($pending !== null) {
        echo "<p class='small text-warning mb-0 mt-2 ce-enhancement-pending-note'>"
            . $escaper->escapeHtml($lang['ControlUpgradePendingNote'] ?? 'A global upgrade request is pending approval for this control.')
            . "</p>";
    }
    echo "</div>";
}

function ce_render_enhancement_global_modal_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    global $lang, $escaper;

    echo "
        <div class='modal fade' id='ceEnhancementGlobalModal' tabindex='-1' aria-hidden='true'>
            <div class='modal-dialog modal-dialog-centered'>
                <div class='modal-content'>
                    <div class='modal-header py-2'>
                        <h5 class='modal-title h6'>" . $escaper->escapeHtml($lang['GlobalControlUpgradeTitle'] ?? 'Global control upgrade') . "</h5>
                        <button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='Close'></button>
                    </div>
                    <div class='modal-body small'>
                        <p class='ce-enh-modal-intro mb-2'>" . $escaper->escapeHtml($lang['GlobalControlUpgradeIntro'] ?? 'This will update all risks using this control after approval.') . "</p>
                        <div class='ce-enh-modal-impact border rounded p-2 bg-light mb-0'></div>
                    </div>
                    <div class='modal-footer py-2'>
                        <button type='button' class='btn btn-sm btn-outline-secondary' data-bs-dismiss='modal'>"
                            . $escaper->escapeHtml($lang['Cancel'] ?? 'Cancel') . "</button>
                        <button type='button' class='btn btn-sm btn-primary ce-enh-modal-confirm'>"
                            . $escaper->escapeHtml($lang['SubmitForApproval'] ?? 'Submit for approval') . "</button>
                    </div>
                </div>
            </div>
        </div>
    ";
}
