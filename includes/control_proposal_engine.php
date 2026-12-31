<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.5 — Control Proposal & Promotion Engine.
 *
 * Proposed controls are tracked outside the master control library until promoted
 * into `framework_controls`. Simulation uses synthetic control IDs only for target/explain.
 */

const CE_PROPOSAL_CONTROL_ID_BASE = 1000000000;

const CE_PROPOSAL_STATUS_DRAFT = 'draft';
const CE_PROPOSAL_STATUS_PROPOSED = 'proposed';
const CE_PROPOSAL_STATUS_UNDER_REVIEW = 'under_review';
const CE_PROPOSAL_STATUS_APPROVED = 'approved';
const CE_PROPOSAL_STATUS_REJECTED = 'rejected';
const CE_PROPOSAL_STATUS_PROMOTED = 'promoted';

const CE_PROPOSAL_SOURCE_MANUAL = 'manual';
const CE_PROPOSAL_SOURCE_RECOMMENDED = 'recommended';
const CE_PROPOSAL_SOURCE_IMPORTED = 'imported';

const CE_PROPOSAL_ACTIVATION_PROPOSED = 'proposed';
const CE_PROPOSAL_ACTIVATION_APPROVED = 'approved';
const CE_PROPOSAL_ACTIVATION_ACTIVE = 'active';
const CE_PROPOSAL_ACTIVATION_REJECTED = 'rejected';

/** CE similarity threshold (fraction 0–1) for duplicate detection. */
const CE_PROPOSAL_CE_SIMILARITY_THRESHOLD = 0.05;

function ce_proposal_tables_ready(): bool
{
    return function_exists('table_exists')
        && table_exists('control_proposals')
        && table_exists('control_proposal_risk_map')
        && table_exists('control_promotion_log');
}

/**
 * L/I CE fractions (0–1) from a proposal row.
 *
 * @param array<string, mixed> $row
 * @return array{el: float, ei: float}
 */
function ce_proposal_ce_li_fractions_from_row(array $row): array
{
    return [
        'el' => max(0.0, min(1.0, (float) ($row['ce_likelihood'] ?? 0))),
        'ei' => max(0.0, min(1.0, (float) ($row['ce_impact'] ?? 0))),
    ];
}

/**
 * Proposal L/I for a promoted library control (via framework_controls.source_proposal_id).
 *
 * @return array{el: float, ei: float}|null
 */
function ce_proposal_ce_li_for_control_id(int $control_id): ?array
{
    if ($control_id <= 0
        || !function_exists('field_exists_in_table')
        || !field_exists_in_table('source_proposal_id', 'framework_controls')
    ) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT p.ce_likelihood, p.ce_impact
         FROM framework_controls fc
         INNER JOIN control_proposals p ON p.id = fc.source_proposal_id
         WHERE fc.id = :cid AND fc.deleted = 0
         LIMIT 1'
    );
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if ($row === false) {
        return null;
    }

    return ce_proposal_ce_li_fractions_from_row($row);
}

function ce_proposal_synthetic_control_id(int $proposal_id): int
{
    return CE_PROPOSAL_CONTROL_ID_BASE + max(0, $proposal_id);
}

function ce_proposal_is_synthetic_control_id(int $control_id): bool
{
    return $control_id >= CE_PROPOSAL_CONTROL_ID_BASE;
}

function ce_proposal_id_from_synthetic(int $control_id): int
{
    return max(0, $control_id - CE_PROPOSAL_CONTROL_ID_BASE);
}

/**
 * @return string[]
 */
function ce_proposal_simulation_statuses(): array
{
    return [
        CE_PROPOSAL_STATUS_DRAFT,
        CE_PROPOSAL_STATUS_PROPOSED,
        CE_PROPOSAL_STATUS_UNDER_REVIEW,
        CE_PROPOSAL_STATUS_APPROVED,
    ];
}

/**
 * Proposal workflow states that must NOT affect target CE (P6.1b strict layering).
 *
 * @return string[]
 */
function ce_proposal_excluded_from_target_ce_statuses(): array
{
    return [
        CE_PROPOSAL_STATUS_DRAFT,
        CE_PROPOSAL_STATUS_PROPOSED,
        CE_PROPOSAL_STATUS_UNDER_REVIEW,
        CE_PROPOSAL_STATUS_REJECTED,
        CE_PROPOSAL_STATUS_PROMOTED,
    ];
}

/**
 * Map proposal DB status → control_state for lifecycle explain.
 */
function ce_proposal_control_state_from_status(string $status): string
{
    if (!function_exists('CE_CONTROL_STATE_PROPOSAL')) {
        require_once __DIR__ . '/ce_control_lifecycle.php';
    }

    return match ($status) {
        CE_PROPOSAL_STATUS_APPROVED => CE_CONTROL_STATE_APPROVED,
        CE_PROPOSAL_STATUS_REJECTED => CE_CONTROL_STATE_PROPOSAL,
        default => CE_CONTROL_STATE_PROPOSAL,
    };
}

function ce_proposal_normalize_fraction($value): float
{
    $v = (float) $value;
    if ($v > 1.0 && $v <= 100.0) {
        $v = $v / 100.0;
    }

    return max(0.0, min(1.0, $v));
}

function ce_proposal_normalize_source(string $source): string
{
    $s = strtolower(trim($source));
    if (in_array($s, [CE_PROPOSAL_SOURCE_RECOMMENDED, CE_PROPOSAL_SOURCE_IMPORTED], true)) {
        return $s;
    }

    return CE_PROPOSAL_SOURCE_MANUAL;
}

function ce_proposal_can_create(): bool
{
    return function_exists('has_permission') && has_permission('plan_mitigations');
}

function ce_proposal_can_approve(): bool
{
    if (function_exists('ce_enhancement_can_approve')) {
        return ce_enhancement_can_approve();
    }

    return function_exists('has_permission')
        && (has_permission('admin') || has_permission('risk_governance') || has_permission('accept_mitigation'));
}

function ce_proposal_can_promote(): bool
{
    return function_exists('has_permission') && has_permission('admin');
}

/**
 * @param array<string, mixed> $data
 * @return array{ok: bool, errors?: string[], warnings?: string[]}
 */
function ce_proposal_validate(array $data): array
{
    global $lang;

    $errors = [];
    $warnings = [];

    $title = trim((string) ($data['title'] ?? ''));
    if ($title === '') {
        $errors[] = $lang['ControlProposalTitleRequired'] ?? 'Title is required.';
    }

    $ce_l = ce_proposal_normalize_fraction($data['ce_likelihood'] ?? $data['ce_l'] ?? 0);
    $ce_i = ce_proposal_normalize_fraction($data['ce_impact'] ?? $data['ce_i'] ?? 0);

    if ($ce_l < 0 || $ce_l > 1.0 || $ce_i < 0 || $ce_i > 1.0) {
        $errors[] = $lang['ControlProposalCeRange'] ?? 'CE likelihood and impact must be between 0% and 100%.';
    }

    if ($title !== '' && ce_proposal_tables_ready()) {
        $dup = ce_proposal_detect_duplicate($title, $ce_l, $ce_i);
        if (!empty($dup['matches'])) {
            $warnings[] = $lang['ControlProposalDuplicateWarning']
                ?? 'A similar control or proposal already exists — consider reusing it.';
        }
    }

    $result = ['ok' => $errors === []];
    if ($errors !== []) {
        $result['errors'] = $errors;
    }
    if ($warnings !== []) {
        $result['warnings'] = $warnings;
    }

    return $result;
}

/**
 * @return array{matches: array<int, array<string, mixed>>, suggest_reuse: bool}
 */
function ce_proposal_detect_duplicate(string $title, float $ce_l, float $ce_i): array
{
    require_once __DIR__ . '/ce_control_reuse_engine.php';

    $result = ce_reuse_check([
        'title' => $title,
        'ce_l' => $ce_l,
        'ce_i' => $ce_i,
    ]);

    $matches = [];
    foreach ($result['candidates'] as $c) {
        $kind = (string) ($c['kind'] ?? $c['target_type'] ?? 'control');
        $matches[] = [
            'kind' => $kind === 'proposal' ? 'proposal' : 'control',
            'id' => (int) ($c['id'] ?? 0),
            'title' => (string) ($c['title'] ?? ''),
            'score' => (float) ($c['score'] ?? 0),
            'status' => (string) ($c['status'] ?? ''),
        ];
    }

    return [
        'matches' => $matches,
        'suggest_reuse' => !empty($result['suggest_reuse']),
        'decision' => $result['decision'] ?? 'new',
        'score' => $result['score'] ?? 0,
        'confidence' => $result['confidence'] ?? 'low',
    ];
}

/**
 * @return array<string, mixed>|null
 */
function ce_proposal_get(int $proposal_id): ?array
{
    if ($proposal_id <= 0 || !ce_proposal_tables_ready()) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM control_proposals WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $proposal_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    db_close($db);

    return $row !== null ? $row : null;
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_proposal_list_for_risk(int $risk_display_id, bool $active_only = true): array
{
    if ($risk_display_id <= 0 || !ce_proposal_tables_ready()) {
        return [];
    }

    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/functions.php';
    }
    $internal = (int) get_internal_risk_id($risk_display_id);
    if ($internal <= 0) {
        return [];
    }

    $db = db_open();
    $map_cols = 'm.risk_id AS map_risk_id, m.is_active AS map_active';
    if (ce_proposal_lifecycle_ready()) {
        $map_cols .= ', m.activation_status, m.activated_control_id, m.activated_at, m.activated_by';
    }
    $sql = "
        SELECT p.*, {$map_cols}
        FROM control_proposal_risk_map m
        INNER JOIN control_proposals p ON p.id = m.proposal_id
        WHERE m.risk_id = :rid
    ";
    if ($active_only) {
        $sql .= ' AND m.is_active = 1';
    }
    $sql .= ' ORDER BY p.updated_at DESC, p.id DESC';

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':rid', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $rows;
}

/**
 * @param array<string, mixed> $data
 * @return array<string, mixed>
 */
function ce_proposal_create(array $data, int $user_id, ?int $risk_display_id = null): array
{
    global $lang;

    if ($user_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_user'];
    }
    if (!ce_proposal_tables_ready()) {
        return ['ok' => false, 'error' => 'table_missing'];
    }

    $validation = ce_proposal_validate($data);
    if (empty($validation['ok'])) {
        return [
            'ok' => false,
            'error' => 'validation',
            'errors' => $validation['errors'] ?? [],
            'warnings' => $validation['warnings'] ?? [],
        ];
    }

    $title = trim((string) ($data['title'] ?? ''));
    $description = trim((string) ($data['description'] ?? ''));
    $ce_l = ce_proposal_normalize_fraction($data['ce_likelihood'] ?? $data['ce_l'] ?? 0);
    $ce_i = ce_proposal_normalize_fraction($data['ce_impact'] ?? $data['ce_i'] ?? 0);
    $source = ce_proposal_normalize_source((string) ($data['source'] ?? CE_PROPOSAL_SOURCE_MANUAL));
    $status = CE_PROPOSAL_STATUS_DRAFT;
    if (!empty($data['submit'])) {
        $status = CE_PROPOSAL_STATUS_UNDER_REVIEW;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO control_proposals
            (title, description, ce_likelihood, ce_impact, source, status, validated, created_by, created_at, updated_at)
         VALUES
            (:title, :desc, :ce_l, :ce_i, :source, :status, 0, :uid, NOW(), NOW())'
    );
    $stmt->bindValue(':title', $title);
    $stmt->bindValue(':desc', $description);
    $stmt->bindValue(':ce_l', $ce_l);
    $stmt->bindValue(':ce_i', $ce_i);
    $stmt->bindValue(':source', $source);
    $stmt->bindValue(':status', $status);
    $stmt->bindValue(':uid', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $proposal_id = (int) $db->lastInsertId();
    db_close($db);

    if ($risk_display_id > 0) {
        ce_proposal_link_to_risk($proposal_id, $risk_display_id);
    }

    require_once __DIR__ . '/ce_control_reuse_engine.php';
    ce_reuse_persist_proposal_metadata($proposal_id, $title, $data['tags'] ?? null);

    $reuse_outcome = trim((string) ($data['reuse_outcome'] ?? ''));
    if ($reuse_outcome !== '' && function_exists('ce_reuse_write_audit')) {
        $audit_action = match ($reuse_outcome) {
            'accepted' => 'REUSE_ACCEPTED',
            'rejected' => 'REUSE_REJECTED',
            'forced_new' => 'FORCED_NEW_CONTROL',
            default => 'REUSE_DECISION_MADE',
        };
        ce_reuse_write_audit($audit_action, $user_id, (int) ($risk_display_id ?? 0), [
            'proposal_id' => $proposal_id,
            'title' => $title,
            'outcome' => $reuse_outcome,
        ]);
    }

    ce_proposal_write_audit('CREATE_PROPOSAL', $proposal_id, $user_id, $risk_display_id, [
        'title' => $title,
        'status' => $status,
    ]);

    return [
        'ok' => true,
        'proposal_id' => $proposal_id,
        'status' => $status,
        'warnings' => $validation['warnings'] ?? [],
        'message' => $lang['ControlProposalCreated'] ?? 'Control proposal saved.',
    ];
}

function ce_proposal_link_to_risk(int $proposal_id, int $risk_display_id): bool
{
    if ($proposal_id <= 0 || $risk_display_id <= 0 || !ce_proposal_tables_ready()) {
        return false;
    }

    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/functions.php';
    }
    $internal = (int) get_internal_risk_id($risk_display_id);
    if ($internal <= 0) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT id FROM control_proposal_risk_map
         WHERE proposal_id = :pid AND risk_id = :rid LIMIT 1'
    );
    $stmt->bindValue(':pid', $proposal_id, PDO::PARAM_INT);
    $stmt->bindValue(':rid', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        $stmt = $db->prepare(
            'UPDATE control_proposal_risk_map SET is_active = 1 WHERE id = :id'
        );
        $stmt->bindValue(':id', (int) $existing['id'], PDO::PARAM_INT);
        $stmt->execute();
    } else {
        if (ce_proposal_lifecycle_ready()) {
            $stmt = $db->prepare(
                "INSERT INTO control_proposal_risk_map
                    (proposal_id, risk_id, is_active, activation_status)
                 VALUES (:pid, :rid, 1, :st)"
            );
            $stmt->bindValue(':st', CE_PROPOSAL_ACTIVATION_PROPOSED);
        } else {
            $stmt = $db->prepare(
                'INSERT INTO control_proposal_risk_map (proposal_id, risk_id, is_active)
                 VALUES (:pid, :rid, 1)'
            );
        }
        $stmt->bindValue(':pid', $proposal_id, PDO::PARAM_INT);
        $stmt->bindValue(':rid', $internal, PDO::PARAM_INT);
        $stmt->execute();
    }

    db_close($db);

    return true;
}

/**
 * @param array<string, mixed> $data
 * @return array<string, mixed>
 */
function ce_proposal_update(int $proposal_id, array $data, int $user_id): array
{
    global $lang;

    $row = ce_proposal_get($proposal_id);
    if ($row === null) {
        return ['ok' => false, 'error' => 'not_found'];
    }

    $status = (string) ($row['status'] ?? '');
    if (in_array($status, [CE_PROPOSAL_STATUS_PROMOTED, CE_PROPOSAL_STATUS_REJECTED], true)) {
        return ['ok' => false, 'error' => 'locked'];
    }

    $validation = ce_proposal_validate($data);
    if (empty($validation['ok'])) {
        return [
            'ok' => false,
            'error' => 'validation',
            'errors' => $validation['errors'] ?? [],
        ];
    }

    $title = trim((string) ($data['title'] ?? $row['title'] ?? ''));
    $description = trim((string) ($data['description'] ?? $row['description'] ?? ''));
    $ce_l = ce_proposal_normalize_fraction($data['ce_likelihood'] ?? $data['ce_l'] ?? $row['ce_likelihood'] ?? 0);
    $ce_i = ce_proposal_normalize_fraction($data['ce_impact'] ?? $data['ce_i'] ?? $row['ce_impact'] ?? 0);
    $source = ce_proposal_normalize_source((string) ($data['source'] ?? $row['source'] ?? CE_PROPOSAL_SOURCE_MANUAL));

    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE control_proposals
         SET title = :title, description = :desc, ce_likelihood = :ce_l, ce_impact = :ce_i,
             source = :source, updated_at = NOW()
         WHERE id = :id'
    );
    $stmt->bindValue(':title', $title);
    $stmt->bindValue(':desc', $description);
    $stmt->bindValue(':ce_l', $ce_l);
    $stmt->bindValue(':ce_i', $ce_i);
    $stmt->bindValue(':source', $source);
    $stmt->bindValue(':id', $proposal_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    ce_proposal_write_audit('UPDATE_PROPOSAL', $proposal_id, $user_id, 0, ['title' => $title]);

    return [
        'ok' => true,
        'proposal_id' => $proposal_id,
        'warnings' => $validation['warnings'] ?? [],
        'message' => $lang['ControlProposalUpdated'] ?? 'Proposal updated.',
    ];
}

function ce_proposal_check_approval(int $proposal_id): bool
{
    $row = ce_proposal_get($proposal_id);
    if ($row === null) {
        return false;
    }

    return (string) ($row['status'] ?? '') === CE_PROPOSAL_STATUS_APPROVED
        && !empty($row['validated']);
}

/**
 * @return array<string, mixed>
 */
function ce_proposal_submit(int $proposal_id, int $user_id): array
{
    global $lang;

    $row = ce_proposal_get($proposal_id);
    if ($row === null) {
        return ['ok' => false, 'error' => 'not_found'];
    }

    $status = (string) ($row['status'] ?? '');
    if (!in_array($status, [CE_PROPOSAL_STATUS_DRAFT, CE_PROPOSAL_STATUS_PROPOSED], true)) {
        return ['ok' => false, 'error' => 'invalid_status'];
    }

    $validation = ce_proposal_validate($row);
    if (empty($validation['ok'])) {
        return [
            'ok' => false,
            'error' => 'validation',
            'errors' => $validation['errors'] ?? [],
        ];
    }

    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE control_proposals
         SET status = :status, updated_at = NOW()
         WHERE id = :id"
    );
    $stmt->bindValue(':status', CE_PROPOSAL_STATUS_UNDER_REVIEW);
    $stmt->bindValue(':id', $proposal_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    ce_proposal_write_audit('SUBMIT_PROPOSAL', $proposal_id, $user_id, 0);

    return [
        'ok' => true,
        'status' => CE_PROPOSAL_STATUS_UNDER_REVIEW,
        'message' => $lang['ControlProposalSubmitted'] ?? 'Proposal submitted for review.',
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_proposal_approve(int $proposal_id, int $user_id): array
{
    global $lang;

    if (!ce_proposal_can_approve()) {
        return ['ok' => false, 'error' => 'permission'];
    }

    $row = ce_proposal_get($proposal_id);
    if ($row === null) {
        return ['ok' => false, 'error' => 'not_found'];
    }

    $status = (string) ($row['status'] ?? '');
    if (!in_array($status, [CE_PROPOSAL_STATUS_PROPOSED, CE_PROPOSAL_STATUS_UNDER_REVIEW], true)) {
        return ['ok' => false, 'error' => 'invalid_status'];
    }

    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE control_proposals
         SET status = :status, validated = 1, reviewed_by = :uid, updated_at = NOW()
         WHERE id = :id"
    );
    $stmt->bindValue(':status', CE_PROPOSAL_STATUS_APPROVED);
    $stmt->bindValue(':uid', $user_id, PDO::PARAM_INT);
    $stmt->bindValue(':id', $proposal_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    if (ce_proposal_lifecycle_ready()) {
        $db = db_open();
        $stmt = $db->prepare(
            "UPDATE control_proposal_risk_map
             SET activation_status = :st
             WHERE proposal_id = :pid AND activation_status != :active"
        );
        $stmt->bindValue(':st', CE_PROPOSAL_ACTIVATION_APPROVED);
        $stmt->bindValue(':active', CE_PROPOSAL_ACTIVATION_ACTIVE);
        $stmt->bindValue(':pid', $proposal_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    }

    ce_proposal_write_audit('APPROVE_PROPOSAL', $proposal_id, $user_id, 0);

    return [
        'ok' => true,
        'status' => CE_PROPOSAL_STATUS_APPROVED,
        'message' => $lang['ControlProposalApproved'] ?? 'Proposal approved.',
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_proposal_reject(int $proposal_id, int $user_id, string $reason = ''): array
{
    global $lang;

    if (!ce_proposal_can_approve()) {
        return ['ok' => false, 'error' => 'permission'];
    }

    $row = ce_proposal_get($proposal_id);
    if ($row === null) {
        return ['ok' => false, 'error' => 'not_found'];
    }

    $status = (string) ($row['status'] ?? '');
    if (!in_array($status, [CE_PROPOSAL_STATUS_PROPOSED, CE_PROPOSAL_STATUS_UNDER_REVIEW], true)) {
        return ['ok' => false, 'error' => 'invalid_status'];
    }

    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE control_proposals
         SET status = :status, validated = 0, reject_reason = :reason, reviewed_by = :uid, updated_at = NOW()
         WHERE id = :id"
    );
    $stmt->bindValue(':status', CE_PROPOSAL_STATUS_REJECTED);
    $stmt->bindValue(':reason', $reason);
    $stmt->bindValue(':uid', $user_id, PDO::PARAM_INT);
    $stmt->bindValue(':id', $proposal_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    if (ce_proposal_lifecycle_ready()) {
        $db = db_open();
        $stmt = $db->prepare(
            'UPDATE control_proposal_risk_map SET activation_status = :st WHERE proposal_id = :pid'
        );
        $stmt->bindValue(':st', CE_PROPOSAL_ACTIVATION_REJECTED);
        $stmt->bindValue(':pid', $proposal_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    }

    ce_proposal_write_audit('REJECT_PROPOSAL', $proposal_id, $user_id, 0, ['reason' => $reason]);

    return [
        'ok' => true,
        'status' => CE_PROPOSAL_STATUS_REJECTED,
        'message' => $lang['ControlProposalRejected'] ?? 'Proposal rejected.',
    ];
}

/**
 * Find an existing library control that can be linked when promote hits a name collision.
 */
function ce_proposal_find_linkable_control_by_title(string $title, int $proposal_id): int
{
    $title_norm = strtolower(trim($title));
    if ($title_norm === '' || !function_exists('table_exists') || !table_exists('framework_controls')) {
        return 0;
    }

    $has_source = function_exists('field_exists_in_table')
        && field_exists_in_table('source_proposal_id', 'framework_controls');

    $db = db_open();
    if ($has_source) {
        $stmt = $db->prepare(
            "SELECT id, source_proposal_id FROM framework_controls
             WHERE deleted = 0 AND LOWER(short_name) = :t
             ORDER BY id ASC LIMIT 1"
        );
    } else {
        $stmt = $db->prepare(
            "SELECT id FROM framework_controls
             WHERE deleted = 0 AND LOWER(short_name) = :t
             ORDER BY id ASC LIMIT 1"
        );
    }
    $stmt->bindValue(':t', $title_norm);
    $stmt->execute();
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if ($existing === false) {
        return 0;
    }

    $control_id = (int) ($existing['id'] ?? 0);
    if ($control_id <= 0) {
        return 0;
    }

    if ($has_source) {
        $source_id = (int) ($existing['source_proposal_id'] ?? 0);
        if ($source_id > 0 && $source_id !== $proposal_id) {
            return 0;
        }
    }

    return $control_id;
}

/**
 * Write proposal L/I CE onto a library control (promoted or linked).
 *
 * @param array<string, mixed> $row
 */
function ce_proposal_sync_catalog_ce_from_row(int $control_id, array $row, int $proposal_id): void
{
    if ($control_id <= 0) {
        return;
    }

    $li = ce_proposal_ce_li_fractions_from_row($row);
    if (!function_exists('ce_design_persist_control_save')) {
        require_once __DIR__ . '/ce_design_operating.php';
    }
    if (function_exists('ce_design_persist_control_save')) {
        ce_design_persist_control_save($control_id, [
            'de_l' => round($li['el'] * 100.0, 2),
            'de_i' => round($li['ei'] * 100.0, 2),
            'ce_design_percent' => (int) round(max($li['el'], $li['ei']) * 100.0),
        ]);
    }

    if (!function_exists('field_exists_in_table')
        || !field_exists_in_table('source_proposal_id', 'framework_controls')
    ) {
        return;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE framework_controls
         SET source_proposal_id = :pid, desired_maturity = 0
         WHERE id = :cid AND deleted = 0'
    );
    $stmt->bindValue(':pid', $proposal_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

/**
 * Create (or reuse) a framework_controls row for an approved proposal.
 *
 * @param array<string, mixed> $row
 * @return array{ok: bool, control_id?: int, error?: string, used_suffix?: bool, linked_existing?: bool}
 */
function ce_proposal_create_library_control_from_row(array $row, int $proposal_id): array
{
    global $lang;

    if (!function_exists('add_framework_control')) {
        require_once __DIR__ . '/governance.php';
    }

    $title = trim((string) ($row['title'] ?? ''));
    if ($title === '') {
        return ['ok' => false, 'error' => 'validation'];
    }

    $li = ce_proposal_ce_li_fractions_from_row($row);
    $ce_l = $li['el'];
    $ce_i = $li['ei'];
    $design_pct = (int) round(max($ce_l, $ce_i) * 100);

    // The proposal model has no control-owner field, so default to the proposal's
    // creator — add_framework_control() requires a valid owner to build the catalog
    // control. Description also falls back to the title when left empty.
    $description = trim((string) ($row['description'] ?? ''));
    $base_payload = [
        'long_name' => $title,
        'description' => $description !== '' ? $description : $title,
        'control_type' => [1],
        'ce_design_percent' => $design_pct,
        'de_l' => round($ce_l * 100.0, 2),
        'de_i' => round($ce_i * 100.0, 2),
        'control_desired_maturity' => 0,
        'source_proposal_id' => $proposal_id,
        'control_owner' => (int) ($row['created_by'] ?? 0),
    ];

    $control_payload = $base_payload + ['short_name' => $title];
    $control_id = add_framework_control($control_payload);
    if ($control_id !== false) {
        require_once __DIR__ . '/ce_control_reuse_engine.php';
        ce_reuse_persist_control_metadata((int) $control_id, $title, $row['tags'] ?? null);

        return ['ok' => true, 'control_id' => (int) $control_id];
    }

    $linked = ce_proposal_find_linkable_control_by_title($title, $proposal_id);
    if ($linked > 0) {
        ce_proposal_sync_catalog_ce_from_row($linked, $row, $proposal_id);

        return ['ok' => true, 'control_id' => $linked, 'linked_existing' => true];
    }

    $suffix = ' [P' . $proposal_id . ']';
    $short_name = $title;
    if (strlen($short_name) + strlen($suffix) > 1000) {
        $short_name = substr($short_name, 0, max(1, 1000 - strlen($suffix)));
    }
    $control_payload = $base_payload + ['short_name' => $short_name . $suffix];
    $control_id = add_framework_control($control_payload);
    if ($control_id === false) {
        $detail = function_exists('get_alert') ? trim(strip_tags((string) get_alert(true))) : '';
        return [
            'ok' => false,
            'error' => 'create_failed',
            'detail' => $detail !== '' ? $detail : ($lang['ControlProposalPromoteFailed'] ?? 'Promotion failed.'),
        ];
    }

    require_once __DIR__ . '/ce_control_reuse_engine.php';
    ce_reuse_persist_control_metadata((int) $control_id, $title, $row['tags'] ?? null);

    return ['ok' => true, 'control_id' => (int) $control_id, 'used_suffix' => true];
}

/**
 * Promote approved proposal into framework_controls (no retroactive risk updates).
 *
 * @return array<string, mixed>
 */
function ce_proposal_promote(int $proposal_id, int $user_id): array
{
    global $lang;

    if (!ce_proposal_can_promote()) {
        return ['ok' => false, 'error' => 'permission'];
    }
    if (!ce_proposal_check_approval($proposal_id)) {
        return ['ok' => false, 'error' => 'not_approved'];
    }

    $row = ce_proposal_get($proposal_id);
    if ($row === null) {
        return ['ok' => false, 'error' => 'not_found'];
    }

    if ((string) ($row['status'] ?? '') === CE_PROPOSAL_STATUS_PROMOTED) {
        return [
            'ok' => false,
            'error' => 'already_promoted',
            'control_id' => (int) ($row['promoted_control_id'] ?? 0),
        ];
    }

    $created = ce_proposal_create_library_control_from_row($row, $proposal_id);
    if (empty($created['ok']) || empty($created['control_id'])) {
        return [
            'ok' => false,
            'error' => (string) ($created['error'] ?? 'create_failed'),
            'detail' => $created['detail'] ?? null,
        ];
    }

    $control_id = (int) $created['control_id'];
    ce_proposal_sync_catalog_ce_from_row($control_id, $row, $proposal_id);

    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE control_proposals
         SET status = :status, promoted_control_id = :cid, updated_at = NOW()
         WHERE id = :id"
    );
    $stmt->bindValue(':status', CE_PROPOSAL_STATUS_PROMOTED);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':id', $proposal_id, PDO::PARAM_INT);
    $stmt->execute();

    $stmt = $db->prepare(
        'INSERT INTO control_promotion_log (proposal_id, control_id, promoted_by, promoted_at)
         VALUES (:pid, :cid, :uid, NOW())'
    );
    $stmt->bindValue(':pid', $proposal_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':uid', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    ce_proposal_write_audit('PROMOTE_CONTROL', $proposal_id, $user_id, 0, [
        'control_id' => $control_id,
    ]);

    $message = $lang['ControlProposalPromoted'] ?? 'Proposal promoted to control library.';
    if (!empty($created['used_suffix'])) {
        $message = $lang['ControlProposalPromotedWithSuffix']
            ?? 'Proposal promoted. A control with the same name already existed — created with a unique name.';
    } elseif (!empty($created['linked_existing'])) {
        $message = $lang['ControlProposalPromotedLinkedExisting']
            ?? 'Proposal linked to the existing control with the same name.';
    }

    return [
        'ok' => true,
        'control_id' => $control_id,
        'proposal_id' => $proposal_id,
        'message' => $message,
    ];
}

/**
 * Rows eligible for target CE (planned layer): approved only when config enabled.
 * Draft/proposed/under_review are workflow-only and excluded per P6.1b.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_proposal_target_ce_rows_for_risk(int $risk_display_id): array
{
    if (!function_exists('ce_guard_wrap')) {
        require_once realpath(__DIR__ . '/ce_guard.php');
    }

    return ce_guard_wrap(
        'ce_proposal_target_ce_rows_for_risk',
        static fn () => ce_proposal_target_ce_rows_for_risk_compute($risk_display_id),
        [$risk_display_id],
        CE_PROFILER_TAG_PROPOSAL
    );
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_proposal_target_ce_rows_for_risk_compute(int $risk_display_id): array
{
    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/functions.php';
    }
    if (!function_exists('ce_control_state_tag_row')) {
        require_once __DIR__ . '/ce_control_lifecycle.php';
    }

    $internal = (int) get_internal_risk_id($risk_display_id);
    $include_pre_approved = ce_target_include_pre_approved_controls();

    $rows = [];
    foreach (ce_proposal_list_for_risk($risk_display_id) as $proposal) {
        $status = (string) ($proposal['status'] ?? '');
        $pid = (int) ($proposal['id'] ?? 0);
        if ($pid <= 0) {
            continue;
        }
        if ($internal > 0 && ce_proposal_map_is_active_on_risk($pid, $internal)) {
            continue;
        }

        $control_state = ce_proposal_control_state_from_status($status);
        if ($control_state !== CE_CONTROL_STATE_APPROVED || !$include_pre_approved) {
            continue;
        }

        if (ce_proposal_lifecycle_ready()) {
            $activation = (string) ($proposal['activation_status'] ?? '');
            if ($activation === CE_PROPOSAL_ACTIVATION_ACTIVE || $activation === CE_PROPOSAL_ACTIVATION_REJECTED) {
                continue;
            }
        }

        $ce_l = (float) ($proposal['ce_likelihood'] ?? 0);
        $ce_i = (float) ($proposal['ce_impact'] ?? 0);
        $title = trim((string) ($proposal['title'] ?? ''));

        $rows[] = ce_control_state_tag_row([
            'control_id' => ce_proposal_synthetic_control_id($pid),
            'short_name' => $title,
            'title' => $title,
            'effectiveness_likelihood' => $ce_l,
            'effectiveness_impact' => $ce_i,
            'ce_likelihood' => $ce_l,
            'ce_impact' => $ce_i,
            'status' => 'planned',
            'is_proposed' => true,
            'proposal_id' => $pid,
            'proposal_status' => $status,
            'control_type_name' => 'preventive',
        ], CE_CONTROL_STATE_APPROVED);
    }

    return $rows;
}

/**
 * All proposal rows for workflow UI / explain exclusions (not target CE unless approved+config).
 *
 * @return array<int, array<string, mixed>>
 */
function ce_proposal_planned_rows_for_risk(int $risk_display_id): array
{
    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/functions.php';
    }
    if (!function_exists('ce_control_state_tag_row')) {
        require_once __DIR__ . '/ce_control_lifecycle.php';
    }

    $internal = (int) get_internal_risk_id($risk_display_id);

    $rows = [];
    foreach (ce_proposal_list_for_risk($risk_display_id) as $proposal) {
        $status = (string) ($proposal['status'] ?? '');
        if (in_array($status, [CE_PROPOSAL_STATUS_REJECTED, CE_PROPOSAL_STATUS_PROMOTED], true)) {
            continue;
        }

        $pid = (int) ($proposal['id'] ?? 0);
        if ($pid > 0 && $internal > 0 && ce_proposal_map_is_active_on_risk($pid, $internal)) {
            continue;
        }
        if ($pid <= 0) {
            continue;
        }

        $ce_l = (float) ($proposal['ce_likelihood'] ?? 0);
        $ce_i = (float) ($proposal['ce_impact'] ?? 0);
        $title = trim((string) ($proposal['title'] ?? ''));

        $rows[] = ce_control_state_tag_row([
            'control_id' => ce_proposal_synthetic_control_id($pid),
            'short_name' => $title,
            'title' => $title,
            'ce_likelihood' => $ce_l,
            'ce_impact' => $ce_i,
            'status' => 'planned',
            'is_proposed' => true,
            'proposal_id' => $pid,
            'proposal_status' => $status,
            'control_type_name' => 'preventive',
        ], ce_proposal_control_state_from_status($status));
    }

    return $rows;
}

/**
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<int, array<string, mixed>>
 */
function ce_proposal_merge_into_planned_controls(int $risk_display_id, array $planned_controls): array
{
    if (!function_exists('ce_control_state_tag_row')) {
        require_once __DIR__ . '/ce_control_lifecycle.php';
    }

    $tagged = [];
    foreach ($planned_controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (!isset($row['control_state'])) {
            $row = ce_control_state_tag_row($row, CE_CONTROL_STATE_PLANNED);
        }
        $tagged[] = $row;
    }

    $proposal_rows = ce_proposal_target_ce_rows_for_risk($risk_display_id);
    if ($proposal_rows === []) {
        return $tagged;
    }

    return array_merge($tagged, $proposal_rows);
}

/**
 * Apply proposal rows to scoring layers (target simulation only).
 *
 * @param array<int, array<string, mixed>> $planned_controls
 * @param array<int, array<string, mixed>> $p5_target_only
 */
function ce_proposal_apply_to_scoring_layers(
    int $risk_display_id,
    array &$planned_controls,
    array &$p5_target_only = []
): void {
    if ($risk_display_id <= 0 || !ce_proposal_tables_ready()) {
        return;
    }

    $proposal_rows = ce_proposal_target_ce_rows_for_risk($risk_display_id);
    if ($proposal_rows === []) {
        return;
    }

    $planned_controls = array_merge($planned_controls, $proposal_rows);
    if ($p5_target_only !== [] || $proposal_rows !== []) {
        $p5_target_only = array_merge($p5_target_only, $proposal_rows);
    }
}

/**
 * Relabel contribution rows for proposed controls and add status metadata.
 *
 * @param array<int, array<string, mixed>> $contributions
 * @return array<int, array<string, mixed>>
 */
function ce_proposal_enrich_contributions(array $contributions): array
{
    foreach ($contributions as $i => $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if (!ce_proposal_is_synthetic_control_id($cid)) {
            continue;
        }
        $contributions[$i]['source'] = 'proposed';
        $contributions[$i]['proposal_id'] = ce_proposal_id_from_synthetic($cid);
        if (empty($contributions[$i]['proposal_status'])) {
            $proposal = ce_proposal_get((int) $contributions[$i]['proposal_id']);
            if ($proposal !== null) {
                $contributions[$i]['proposal_status'] = (string) ($proposal['status'] ?? '');
            }
        }
        $name = (string) ($row['name'] ?? '');
        if ($name !== '' && !str_contains($name, '(Proposed)')) {
            $contributions[$i]['name'] = $name . ' (Proposed)';
        }
    }

    return $contributions;
}

function ce_proposal_status_badge_class(string $status): string
{
    return match ($status) {
        CE_PROPOSAL_STATUS_DRAFT => 'secondary',
        CE_PROPOSAL_STATUS_PROPOSED => 'primary',
        CE_PROPOSAL_STATUS_UNDER_REVIEW => 'warning',
        CE_PROPOSAL_STATUS_APPROVED => 'success',
        CE_PROPOSAL_STATUS_REJECTED => 'danger',
        CE_PROPOSAL_STATUS_PROMOTED => 'info',
        default => 'secondary',
    };
}

function ce_proposal_status_label(string $status): string
{
    global $lang;

    $map = [
        CE_PROPOSAL_STATUS_DRAFT => $lang['ControlProposalStatusDraft'] ?? 'Draft',
        CE_PROPOSAL_STATUS_PROPOSED => $lang['ControlProposalStatusProposed'] ?? 'Proposed',
        CE_PROPOSAL_STATUS_UNDER_REVIEW => $lang['ControlProposalStatusUnderReview'] ?? 'Under Review',
        CE_PROPOSAL_STATUS_APPROVED => $lang['ControlProposalStatusApproved'] ?? 'Approved',
        CE_PROPOSAL_STATUS_REJECTED => $lang['ControlProposalStatusRejected'] ?? 'Rejected',
        CE_PROPOSAL_STATUS_PROMOTED => $lang['ControlProposalStatusPromoted'] ?? 'Promoted',
    ];

    return $map[$status] ?? ucfirst(str_replace('_', ' ', $status));
}

/**
 * @param array<string, mixed> $meta
 */
function ce_proposal_write_audit(
    string $action,
    int $proposal_id,
    int $user_id,
    int $risk_display_id = 0,
    array $meta = []
): void {
    if (!function_exists('write_log')) {
        return;
    }

    $detail = $action . ' proposal #' . $proposal_id;
    if ($meta !== []) {
        $detail .= ' ' . json_encode($meta, JSON_UNESCAPED_UNICODE);
    }

    if ($risk_display_id > 0) {
        write_log($risk_display_id, $user_id, $detail, 'risk');
    }
    write_log($proposal_id + 500000, $user_id, $detail, 'control');
}

function ce_proposal_lifecycle_ready(): bool
{
    return ce_proposal_tables_ready()
        && function_exists('field_exists_in_table')
        && field_exists_in_table('activation_status', 'control_proposal_risk_map');
}

/**
 * @return array<string, mixed>|null
 */
function ce_proposal_get_risk_map(int $proposal_id, int $internal_risk_id): ?array
{
    if ($proposal_id <= 0 || $internal_risk_id <= 0 || !ce_proposal_tables_ready()) {
        return null;
    }

    $db = db_open();
    $cols = 'id, proposal_id, risk_id, is_active';
    if (ce_proposal_lifecycle_ready()) {
        $cols .= ', activation_status, activated_control_id, activated_at, activated_by, approval_note';
    }
    $stmt = $db->prepare(
        "SELECT {$cols} FROM control_proposal_risk_map
         WHERE proposal_id = :pid AND risk_id = :rid LIMIT 1"
    );
    $stmt->bindValue(':pid', $proposal_id, PDO::PARAM_INT);
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    db_close($db);

    return $row;
}

function ce_proposal_sync_map_activation_status(int $proposal_id, int $internal_risk_id, string $activation_status): void
{
    if (!ce_proposal_lifecycle_ready() || $proposal_id <= 0 || $internal_risk_id <= 0) {
        return;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE control_proposal_risk_map
         SET activation_status = :st
         WHERE proposal_id = :pid AND risk_id = :rid'
    );
    $stmt->bindValue(':st', $activation_status);
    $stmt->bindValue(':pid', $proposal_id, PDO::PARAM_INT);
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

/**
 * Lifecycle bucket for UI grouping.
 */
function ce_proposal_lifecycle_bucket(array $row): string
{
    if (ce_proposal_lifecycle_ready()) {
        $activation = (string) ($row['activation_status'] ?? '');
        if ($activation === CE_PROPOSAL_ACTIVATION_ACTIVE) {
            return 'active';
        }
        if ($activation === CE_PROPOSAL_ACTIVATION_REJECTED) {
            return 'rejected';
        }
        if ($activation === CE_PROPOSAL_ACTIVATION_APPROVED) {
            return 'approved';
        }
    }

    $status = (string) ($row['status'] ?? '');
    if ($status === CE_PROPOSAL_STATUS_REJECTED) {
        return 'rejected';
    }
    if ($status === CE_PROPOSAL_STATUS_APPROVED || $status === CE_PROPOSAL_STATUS_PROMOTED) {
        return 'approved';
    }

    return 'proposed';
}

/**
 * @return array{proposed: array<int, array<string, mixed>>, approved: array<int, array<string, mixed>>, active: array<int, array<string, mixed>>, rejected: array<int, array<string, mixed>>}
 */
function ce_proposal_group_lifecycle_for_risk(int $risk_display_id): array
{
    $groups = [
        'proposed' => [],
        'approved' => [],
        'active' => [],
        'rejected' => [],
    ];

    foreach (ce_proposal_list_for_risk($risk_display_id) as $row) {
        $bucket = ce_proposal_lifecycle_bucket($row);
        if (!isset($groups[$bucket])) {
            $bucket = 'proposed';
        }
        $groups[$bucket][] = $row;
    }

    return $groups;
}

function ce_proposal_map_is_active_on_risk(int $proposal_id, int $internal_risk_id): bool
{
    $map = ce_proposal_get_risk_map($proposal_id, $internal_risk_id);
    if ($map === null) {
        return false;
    }

    return ce_proposal_lifecycle_ready()
        && (string) ($map['activation_status'] ?? '') === CE_PROPOSAL_ACTIVATION_ACTIVE;
}

function ce_proposal_can_activate_on_risk(): bool
{
    return ce_proposal_can_approve() || ce_proposal_can_create();
}

function ce_proposal_link_control_to_mitigation(int $internal_risk_id, int $control_id): bool
{
    if ($internal_risk_id <= 0 || $control_id <= 0 || !table_exists('mitigation_to_controls')) {
        return false;
    }

    $mitigation_id = (int) get_mitigation_id($internal_risk_id);
    if ($mitigation_id <= 0 && function_exists('ce_import_ensure_mitigation')) {
        require_once __DIR__ . '/ce_implicit_controls.php';
        $uid = (int) ($_SESSION['uid'] ?? 0);
        $mitigation_id = ce_import_ensure_mitigation($internal_risk_id, $uid);
    }
    if ($mitigation_id <= 0) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT 1 FROM mitigation_to_controls WHERE mitigation_id = :mid AND control_id = :cid LIMIT 1'
    );
    $stmt->bindValue(':mid', $mitigation_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    if ($stmt->fetchColumn()) {
        db_close($db);

        return true;
    }

    $stmt = $db->prepare(
        'INSERT INTO mitigation_to_controls (mitigation_id, control_id, validation_owner, validation_mitigation_percent)
         VALUES (:mid, :cid, 0, 0)'
    );
    $stmt->bindValue(':mid', $mitigation_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $ok = $stmt->execute();
    db_close($db);

    return (bool) $ok;
}

function ce_proposal_remove_planned_row(int $internal_risk_id, int $control_id): void
{
    if ($internal_risk_id <= 0 || $control_id <= 0 || !table_exists('risk_control_effectiveness')) {
        return;
    }

    $cmGuard = (function_exists('field_exists_in_table') && field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness'))
        ? ' AND cm_risk_control_assessment_id IS NULL'
        : '';
    $db = db_open();
    $stmt = $db->prepare(
        "DELETE FROM risk_control_effectiveness
         WHERE risk_id = :rid AND control_id = :cid AND status = 'planned'{$cmGuard}"
    );
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

function ce_proposal_set_rce_source_proposal(int $internal_risk_id, int $control_id, int $proposal_id): void
{
    if ($proposal_id <= 0 || !table_exists('risk_control_effectiveness')
        || !field_exists_in_table('source_proposal_id', 'risk_control_effectiveness')
    ) {
        return;
    }

    $cmGuard = (function_exists('field_exists_in_table') && field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness'))
        ? ' AND cm_risk_control_assessment_id IS NULL'
        : '';
    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE risk_control_effectiveness
         SET source_proposal_id = :pid
         WHERE risk_id = :rid AND control_id = :cid AND status = 'current'{$cmGuard}"
    );
    $stmt->bindValue(':pid', $proposal_id, PDO::PARAM_INT);
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

/**
 * Promote approved proposal to ACTIVE current control on a risk (P6.1b lifecycle).
 *
 * @return array<string, mixed>
 */
function ce_proposal_activate_on_risk(int $proposal_id, int $risk_display_id, int $user_id): array
{
    global $lang;

    if (!ce_proposal_can_activate_on_risk()) {
        return ['ok' => false, 'error' => 'permission'];
    }
    if (!ce_proposal_check_approval($proposal_id)) {
        return ['ok' => false, 'error' => 'not_approved'];
    }

    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/functions.php';
    }
    $internal = (int) get_internal_risk_id($risk_display_id);
    if ($internal <= 0) {
        return ['ok' => false, 'error' => 'invalid_risk'];
    }

    if (ce_proposal_map_is_active_on_risk($proposal_id, $internal)) {
        $map = ce_proposal_get_risk_map($proposal_id, $internal);

        return [
            'ok' => false,
            'error' => 'already_active',
            'control_id' => (int) ($map['activated_control_id'] ?? 0),
        ];
    }

    $row = ce_proposal_get($proposal_id);
    if ($row === null) {
        return ['ok' => false, 'error' => 'not_found'];
    }

    if (!function_exists('ce_event_pipeline_skip_activation_scoring')) {
        require_once __DIR__ . '/ce_event_state_cache.php';
    }
    $event_full = ce_event_pipeline_skip_activation_scoring();
    $current_before = 0;
    if ($event_full) {
        $db_sc = db_open();
        $stmt_sc = $db_sc->prepare('SELECT current_risk FROM risk_scoring WHERE id = :id LIMIT 1');
        $stmt_sc->bindValue(':id', $internal, PDO::PARAM_INT);
        $stmt_sc->execute();
        $current_before = (int) round((float) ($stmt_sc->fetchColumn() ?: 0));
        db_close($db_sc);
    } else {
        if (!function_exists('get_risk_scores')) {
            require_once __DIR__ . '/ce_risk_scoring.php';
        }
        $scores_before = get_risk_scores($risk_display_id);
        $current_before = (int) round((float) ($scores_before['current']['score_display'] ?? $scores_before['current']['score'] ?? 0));
    }

    $control_id = (int) ($row['promoted_control_id'] ?? 0);
    if ($control_id <= 0) {
        $created = ce_proposal_create_library_control_from_row($row, $proposal_id);
        if (empty($created['ok']) || empty($created['control_id'])) {
            return [
                'ok' => false,
                'error' => (string) ($created['error'] ?? 'create_failed'),
                'detail' => $created['detail'] ?? null,
            ];
        }
        $control_id = (int) $created['control_id'];
        ce_proposal_sync_catalog_ce_from_row($control_id, $row, $proposal_id);

        $db = db_open();
        $stmt = $db->prepare(
            'UPDATE control_proposals SET promoted_control_id = :cid, updated_at = NOW() WHERE id = :id'
        );
        $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $stmt->bindValue(':id', $proposal_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    }

    if (!ce_proposal_link_control_to_mitigation($internal, $control_id)) {
        return ['ok' => false, 'error' => 'mitigation_link_failed'];
    }

    $li = ce_proposal_ce_li_fractions_from_row($row);
    if (!function_exists('ce_upsert_control_effectiveness')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $seen = [];
    $ok = ce_upsert_control_effectiveness(
        $internal,
        $control_id,
        $li['el'],
        $li['ei'],
        'current',
        $seen,
        null,
        null,
        'proposal_activation',
        null,
        null,
        null,
        null,
        null,
        null,
        null,
        null,
        null,
        null,
        true
    );
    if (!$ok) {
        return ['ok' => false, 'error' => 'ce_upsert_failed'];
    }

    ce_proposal_remove_planned_row($internal, $control_id);
    ce_proposal_set_rce_source_proposal($internal, $control_id, $proposal_id);

    if (ce_proposal_lifecycle_ready()) {
        $db = db_open();
        $stmt = $db->prepare(
            'UPDATE control_proposal_risk_map
             SET activation_status = :st, activated_control_id = :cid,
                 activated_at = NOW(), activated_by = :uid
             WHERE proposal_id = :pid AND risk_id = :rid'
        );
        $stmt->bindValue(':st', CE_PROPOSAL_ACTIVATION_ACTIVE);
        $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $stmt->bindValue(':uid', $user_id, PDO::PARAM_INT);
        $stmt->bindValue(':pid', $proposal_id, PDO::PARAM_INT);
        $stmt->bindValue(':rid', $internal, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    }

    if (!function_exists('ce_event_emit_control_promoted')) {
        require_once __DIR__ . '/ce_event_dispatcher.php';
    }
    ce_event_emit_control_promoted($risk_display_id, $control_id, $li['el'], $li['ei'], 'p6');

    if ($event_full) {
        if (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce($risk_display_id);
        }
        if (!function_exists('ce_cache_try_build_scores_from_state')) {
            require_once __DIR__ . '/ce_event_state_cache.php';
        }
        $scores_after = ce_cache_try_build_scores_from_state($risk_display_id);
        $current_after = $scores_after !== false
            ? (int) round((float) ($scores_after['current']['score_display'] ?? $scores_after['current']['score'] ?? 0))
            : $current_before;
    } else {
        if (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce($risk_display_id);
        }

        if (!function_exists('get_risk_scores')) {
            require_once __DIR__ . '/ce_risk_scoring.php';
        }
        $scores_after = get_risk_scores($risk_display_id);
        $current_after = (int) round((float) ($scores_after['current']['score_display'] ?? $scores_after['current']['score'] ?? 0));
    }

    if ($current_after > $current_before) {
        return [
            'ok' => false,
            'error' => 'promotion_increased_risk',
            'current_before' => $current_before,
            'current_after' => $current_after,
        ];
    }

    ce_proposal_write_audit('ACTIVATE_ON_RISK', $proposal_id, $user_id, $risk_display_id, [
        'control_id' => $control_id,
        'current_before' => $current_before,
        'current_after' => $current_after,
    ]);

    return [
        'ok' => true,
        'control_id' => $control_id,
        'proposal_id' => $proposal_id,
        'current_before' => $current_before,
        'current_after' => $current_after,
        'message' => $lang['ControlProposalActivatedOnRisk']
            ?? sprintf('Control activated on risk. Current risk: %d → %d.', $current_before, $current_after),
    ];
}

/**
 * @return array{narrative: string, pending_proposals: int, active_proposals: int}
 */
function ce_proposal_lifecycle_explain_context(int $risk_display_id, int $current_score, int $target_score): array
{
    $groups = ce_proposal_group_lifecycle_for_risk($risk_display_id);
    $pending = count($groups['proposed']) + count($groups['approved']);
    $active = count($groups['active']);

    $narrative = '';
    if ($pending > 0 && $target_score < $current_score) {
        $narrative = sprintf(
            'This target plan proposes %d control(s) that would reduce risk from %d → %d. '
            . 'However, these controls are not yet active and do not affect current risk.',
            $pending,
            $current_score,
            $target_score
        );
    } elseif ($active > 0 && $current_score <= $target_score) {
        $narrative = sprintf(
            'Following approval and activation, current risk has been reduced to %d.',
            $current_score
        );
    }

    return [
        'narrative' => $narrative,
        'pending_proposals' => $pending,
        'active_proposals' => $active,
    ];
}
