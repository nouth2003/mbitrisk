<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

const RBAC_SOD_REMEDIATION_STATUSES = ['OPEN', 'ACCEPTED_RISK', 'IN_PROGRESS', 'RESOLVED'];

const RBAC_SOD_REMEDIATION_ACTIVE_STATUSES = ['OPEN', 'ACCEPTED_RISK', 'IN_PROGRESS'];

/** Escalation level labels (notification hook / UI). */
const RBAC_SOD_ESCALATION_LABELS = [
    0 => 'none',
    1 => 'manager',
    2 => 'director',
    3 => 'admin',
];

/** Escalation level → accountable role slug. */
const RBAC_SOD_ESCALATION_ROLE_BY_LEVEL = [
    1 => 'TEAM_LEAD',
    2 => 'CENTER_DIRECTOR',
    3 => 'GLOBAL_ADMIN',
];

/**
 * Org context for a violating user (team/center from role_scopes).
 *
 * @return array{team_id:?int, center_id:?int}
 */
function rbac_sod_resolve_user_org_context(int $user_id): array
{
    $team_id = null;
    $center_id = null;

    foreach (get_user_assignments($user_id) as $a) {
        $st = (string) ($a['scope_type'] ?? '');
        if ($st === 'TEAM' && !empty($a['team_id'])) {
            $team_id = (int) $a['team_id'];
        }
        if ($st === 'CENTER' && !empty($a['center_id'])) {
            $center_id = (int) $a['center_id'];
        }
    }

    if ($team_id !== null && $center_id === null) {
        try {
            $db = db_open();
            $stmt = $db->prepare('SELECT center_id FROM team WHERE value = :tid LIMIT 1');
            $stmt->execute([':tid' => $team_id]);
            $cid = $stmt->fetchColumn();
            db_close($db);
            if ($cid !== false && (int) $cid > 0) {
                $center_id = (int) $cid;
            }
        } catch (Throwable $e) {
            // ignore
        }
    }

    return ['team_id' => $team_id, 'center_id' => $center_id];
}

/**
 * Find a user holding $role_slug in the same org scope as the violation user (excludes violator).
 */
function rbac_sod_find_role_holder_in_scope(string $role_slug, array $context, int $exclude_user_id): int
{
    if (!rbac_sod_table_exists('role_scopes')) {
        return 0;
    }

    $role_slug = rbac_sod_normalize_role_slug($role_slug);
    $team_id = $context['team_id'] ?? null;
    $center_id = $context['center_id'] ?? null;

    try {
        $db = db_open();

        if ($role_slug === 'GLOBAL_ADMIN') {
            $stmt = $db->prepare(
                'SELECT rs.user_id FROM role_scopes rs
                 INNER JOIN roles r ON r.id = rs.role_id
                 WHERE r.slug = :slug AND rs.scope_type = \'GLOBAL\'
                   AND rs.user_id > 0 AND rs.user_id != :excl
                 ORDER BY rs.id ASC LIMIT 1'
            );
            $stmt->execute([':slug' => $role_slug, ':excl' => $exclude_user_id]);
            $uid = $stmt->fetchColumn();
            db_close($db);

            return $uid !== false ? (int) $uid : 0;
        }

        if ($role_slug === 'TEAM_LEAD' && $team_id !== null && $team_id > 0) {
            $stmt = $db->prepare(
                'SELECT rs.user_id FROM role_scopes rs
                 INNER JOIN roles r ON r.id = rs.role_id
                 WHERE r.slug = :slug AND rs.scope_type = \'TEAM\'
                   AND rs.team_id = :tid
                   AND rs.user_id > 0 AND rs.user_id != :excl
                 ORDER BY rs.id ASC LIMIT 1'
            );
            $stmt->execute([':slug' => $role_slug, ':tid' => $team_id, ':excl' => $exclude_user_id]);
            $uid = $stmt->fetchColumn();
            db_close($db);

            return $uid !== false ? (int) $uid : 0;
        }

        if ($role_slug === 'CENTER_DIRECTOR' && $center_id !== null && $center_id > 0) {
            $stmt = $db->prepare(
                'SELECT rs.user_id FROM role_scopes rs
                 INNER JOIN roles r ON r.id = rs.role_id
                 LEFT JOIN team t ON rs.scope_type = \'TEAM\' AND rs.team_id = t.value
                 WHERE r.slug = :slug AND rs.user_id > 0 AND rs.user_id != :excl
                   AND (
                     (rs.scope_type = \'CENTER\' AND rs.center_id = :cid)
                     OR (rs.scope_type = \'TEAM\' AND t.center_id = :cid)
                   )
                 ORDER BY rs.id ASC LIMIT 1'
            );
            $stmt->execute([':slug' => $role_slug, ':cid' => $center_id, ':excl' => $exclude_user_id]);
            $uid = $stmt->fetchColumn();
            db_close($db);

            return $uid !== false ? (int) $uid : 0;
        }

        db_close($db);
    } catch (Throwable $e) {
        error_log('rbac_sod_find_role_holder_in_scope: ' . $e->getMessage());
    }

    return 0;
}

/**
 * Resolve escalation accountable owner for a violating user.
 */
function rbac_get_escalation_owner(int $user_id, int $level): int
{
    if ($user_id <= 0 || $level <= 0) {
        return 0;
    }

    $role = RBAC_SOD_ESCALATION_ROLE_BY_LEVEL[$level] ?? 'GLOBAL_ADMIN';
    $context = rbac_sod_resolve_user_org_context($user_id);

    $owner = rbac_sod_find_role_holder_in_scope($role, $context, $user_id);
    if ($owner > 0) {
        return $owner;
    }

    if ($level === 1 && ($context['center_id'] ?? 0) > 0) {
        $owner = rbac_sod_find_role_holder_in_scope('CENTER_DIRECTOR', $context, $user_id);
        if ($owner > 0) {
            return $owner;
        }
    }

    return rbac_sod_find_role_holder_in_scope('GLOBAL_ADMIN', ['team_id' => null, 'center_id' => null], $user_id);
}

function rbac_sod_escalation_log_table_exists(): bool
{
    return rbac_sod_table_exists('rbac_sod_escalation_log');
}

function rbac_sod_log_escalation_reassignment(
    int $remediation_id,
    ?int $old_owner,
    int $new_owner,
    int $escalation_level
): void {
    if ($remediation_id <= 0 || $new_owner <= 0) {
        return;
    }

    if (!rbac_sod_escalation_log_table_exists()) {
        error_log(sprintf(
            '[RBAC_SOD_ESC] remediation=%d level=%d owner %s -> %d',
            $remediation_id,
            $escalation_level,
            $old_owner === null ? 'null' : (string) $old_owner,
            $new_owner
        ));

        return;
    }

    try {
        $db = db_open();
        $stmt = $db->prepare(
            'INSERT INTO rbac_sod_escalation_log
             (remediation_id, old_owner_user_id, new_owner_user_id, escalation_level)
             VALUES (:rid, :old, :new, :lvl)'
        );
        $stmt->execute([
            ':rid' => $remediation_id,
            ':old' => $old_owner,
            ':new' => $new_owner,
            ':lvl' => $escalation_level,
        ]);
        db_close($db);
    } catch (Throwable $e) {
        error_log('rbac_sod_log_escalation_reassignment: ' . $e->getMessage());
    }
}

/**
 * @return array{reassigned_count:int, escalated_items_by_level:array<string,int>}
 */
function rbac_sod_escalation_stats(): array
{
    $by_level = ['1' => 0, '2' => 0, '3' => 0];
    $reassigned = 0;

    if (!rbac_sod_table_exists('rbac_sod_remediation')) {
        return ['reassigned_count' => 0, 'escalated_items_by_level' => $by_level];
    }

    try {
        $db = db_open();
        $stmt = $db->query(
            "SELECT escalation_level, COUNT(*) AS c FROM rbac_sod_remediation
             WHERE status != 'RESOLVED' AND escalation_level >= 1
             GROUP BY escalation_level"
        );
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $lvl = (string) (int) ($row['escalation_level'] ?? 0);
            if (isset($by_level[$lvl])) {
                $by_level[$lvl] = (int) $row['c'];
            }
        }

        if (rbac_sod_escalation_log_table_exists()) {
            $reassigned = (int) $db->query('SELECT COUNT(*) FROM rbac_sod_escalation_log')->fetchColumn();
        }
        db_close($db);
    } catch (Throwable $e) {
        error_log('rbac_sod_escalation_stats: ' . $e->getMessage());
    }

    return ['reassigned_count' => $reassigned, 'escalated_items_by_level' => $by_level];
}

/**
 * Enrich remediation row with escalation owner display fields.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function rbac_sod_remediation_enrich_escalation_owner(array $row): array
{
    $uid = (int) ($row['user_id'] ?? 0);
    $level = (int) ($row['escalation_level'] ?? 0);
    $current_owner = isset($row['owner_user_id']) ? (int) $row['owner_user_id'] : 0;

    $escalation_owner_id = $level > 0 ? rbac_get_escalation_owner($uid, $level) : 0;
    $row['escalation_owner_user_id'] = $escalation_owner_id > 0 ? $escalation_owner_id : null;

    if ($escalation_owner_id > 0) {
        try {
            $db = db_open();
            $stmt = $db->prepare('SELECT name FROM user WHERE value = :v LIMIT 1');
            $stmt->execute([':v' => $escalation_owner_id]);
            $name = $stmt->fetchColumn();
            db_close($db);
            $row['escalation_owner_name'] = $name !== false ? (string) $name : null;
        } catch (Throwable $e) {
            $row['escalation_owner_name'] = null;
        }
    } else {
        $row['escalation_owner_name'] = null;
    }

    $row['owner_escalated'] = $level >= 1
        && $current_owner > 0
        && $escalation_owner_id > 0
        && $current_owner === $escalation_owner_id;

    return $row;
}

function rbac_sod_sla_days_for_severity(string $severity): int
{
    return strtoupper($severity) === 'LOW'
        ? (int) (defined('RBAC_SOD_SLA_DAYS_LOW') ? RBAC_SOD_SLA_DAYS_LOW : 30)
        : (int) (defined('RBAC_SOD_SLA_DAYS_HIGH') ? RBAC_SOD_SLA_DAYS_HIGH : 7);
}

/**
 * Default due date from detected_at (or today) + SLA days.
 */
function rbac_sod_remediation_default_due_date(string $severity, ?string $detected_at = null): string
{
    $days = rbac_sod_sla_days_for_severity($severity);
    $base = $detected_at !== null && $detected_at !== ''
        ? date('Y-m-d', strtotime($detected_at))
        : date('Y-m-d');

    return date('Y-m-d', strtotime($base . " +{$days} days"));
}

function rbac_sod_remediation_escalation_label(int $level): string
{
    return RBAC_SOD_ESCALATION_LABELS[$level] ?? 'none';
}

/**
 * Days past due_date (0 if not yet due or no due_date).
 */
function rbac_sod_remediation_days_past_due(array $row): int
{
    if (($row['status'] ?? '') === 'RESOLVED') {
        return 0;
    }
    $due = $row['due_date'] ?? null;
    if ($due === null || $due === '') {
        return 0;
    }
    $due_ts = strtotime((string) $due);
    $today_ts = strtotime(date('Y-m-d'));
    if ($due_ts === false || $due_ts >= $today_ts) {
        return 0;
    }

    return (int) floor(($today_ts - $due_ts) / 86400);
}

/**
 * Overdue when active and due_date is before today.
 */
function rbac_sod_remediation_is_overdue(array $row): bool
{
    if (($row['status'] ?? '') === 'RESOLVED') {
        return false;
    }
    $due = $row['due_date'] ?? null;
    if ($due === null || $due === '') {
        return false;
    }

    return (string) $due < date('Y-m-d');
}

/**
 * Escalation from days past due: +3 → 1, +7 → 2, +14 → 3.
 */
function rbac_sod_remediation_compute_escalation_level(array $row): int
{
    if (!rbac_sod_remediation_is_overdue($row)) {
        return 0;
    }
    $days = rbac_sod_remediation_days_past_due($row);
    if ($days >= 14) {
        return 3;
    }
    if ($days >= 7) {
        return 2;
    }
    if ($days >= 3) {
        return 1;
    }

    return 0;
}

/**
 * Apply SLA due_date (if NULL) and persist escalation_level for one row.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function rbac_sod_remediation_apply_sla_to_row(array $row): array
{
    if (!rbac_sod_table_exists('rbac_sod_remediation')) {
        return $row;
    }

    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0) {
        return $row;
    }

    $due = $row['due_date'] ?? null;
    $severity = (string) ($row['severity'] ?? 'HIGH');
    $detected = (string) ($row['detected_at'] ?? '');
    $new_due = null;
    if ($due === null || $due === '') {
        $new_due = rbac_sod_remediation_default_due_date($severity, $detected);
        $row['due_date'] = $new_due;
    }

    $status = (string) ($row['status'] ?? '');
    $previous_level = (int) ($row['escalation_level'] ?? 0);
    $violation_user_id = (int) ($row['user_id'] ?? 0);
    $old_owner = isset($row['owner_user_id']) && $row['owner_user_id'] !== ''
        ? (int) $row['owner_user_id']
        : null;

    $row['is_overdue'] = rbac_sod_remediation_is_overdue($row);
    $row['days_past_due'] = rbac_sod_remediation_days_past_due($row);
    $level = rbac_sod_remediation_compute_escalation_level($row);
    $row['escalation_level'] = $level;
    $row['escalation_label'] = rbac_sod_remediation_escalation_label($level);

    $new_owner = null;
    if ($status !== 'RESOLVED' && $level > $previous_level) {
        $escalation_owner = rbac_get_escalation_owner($violation_user_id, $level);
        if ($escalation_owner > 0 && $escalation_owner !== $old_owner) {
            $new_owner = $escalation_owner;
            $row['owner_user_id'] = $escalation_owner;
            rbac_sod_log_escalation_reassignment($id, $old_owner, $escalation_owner, $level);
        }
    }

    try {
        $db = db_open();
        $sets = [];
        $params = [':id' => $id];
        if ($new_due !== null) {
            $sets[] = 'due_date = :due';
            $params[':due'] = $new_due;
        }
        if (rbac_sod_remediation_has_escalation_column()) {
            $sets[] = 'escalation_level = :esc';
            $params[':esc'] = $level;
        }
        if ($new_owner !== null) {
            $sets[] = 'owner_user_id = :owner';
            $params[':owner'] = $new_owner;
        }
        if ($sets !== []) {
            $db->prepare('UPDATE rbac_sod_remediation SET ' . implode(', ', $sets) . ' WHERE id = :id')
                ->execute($params);
        }
        db_close($db);
    } catch (Throwable $e) {
        error_log('rbac_sod_remediation_apply_sla_to_row: ' . $e->getMessage());
    }

    return rbac_sod_remediation_enrich_escalation_owner($row);
}

function rbac_sod_remediation_has_escalation_column(): bool
{
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    if (!rbac_sod_table_exists('rbac_sod_remediation')) {
        $has = false;

        return false;
    }
    try {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT 1 FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = :t AND column_name = :c LIMIT 1'
        );
        $stmt->execute([':t' => 'rbac_sod_remediation', ':c' => 'escalation_level']);
        $has = (bool) $stmt->fetchColumn();
        db_close($db);
    } catch (Throwable $e) {
        $has = false;
    }

    return $has;
}

/**
 * Process SLA + escalation for all non-resolved remediation rows.
 */
function rbac_sod_remediation_process_sla_batch(): void
{
    if (!rbac_sod_table_exists('rbac_sod_remediation')) {
        return;
    }

    try {
        $db = db_open();
        $stmt = $db->query(
            "SELECT * FROM rbac_sod_remediation WHERE status != 'RESOLVED'"
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        db_close($db);
        foreach ($rows as $row) {
            rbac_sod_remediation_apply_sla_to_row($row);
        }
    } catch (Throwable $e) {
        error_log('rbac_sod_remediation_process_sla_batch: ' . $e->getMessage());
    }
}

/**
 * Notification hook: overdue items with escalation level and owner (no email).
 *
 * @return list<array<string, mixed>>
 */
function rbac_sod_remediation_get_escalations(): array
{
    rbac_sod_remediation_process_sla_batch();
    $map = rbac_sod_remediation_fetch_map(false);
    $out = [];

    foreach ($map as $row) {
        if (!($row['is_overdue'] ?? false)) {
            continue;
        }
        $level = (int) ($row['escalation_level'] ?? 0);
        $out[] = [
            'remediation_id' => (int) ($row['id'] ?? 0),
            'user_id' => (int) ($row['user_id'] ?? 0),
            'role_1' => $row['role_1'] ?? '',
            'role_2' => $row['role_2'] ?? '',
            'severity' => $row['severity'] ?? 'HIGH',
            'status' => $row['status'] ?? '',
            'due_date' => $row['due_date'] ?? null,
            'days_past_due' => (int) ($row['days_past_due'] ?? 0),
            'escalation_level' => $level,
            'escalation_label' => $row['escalation_label'] ?? rbac_sod_remediation_escalation_label($level),
            'owner_user_id' => $row['owner_user_id'] ?? null,
            'owner_name' => $row['owner_name'] ?? null,
            'escalation_owner_user_id' => $row['escalation_owner_user_id'] ?? null,
            'escalation_owner_name' => $row['escalation_owner_name'] ?? null,
            'owner_escalated' => (bool) ($row['owner_escalated'] ?? false),
            'is_overdue' => true,
        ];
    }

    usort($out, static function ($a, $b) {
        return ($b['escalation_level'] <=> $a['escalation_level'])
            ?: ($b['days_past_due'] <=> $a['days_past_due']);
    });

    return $out;
}

/**
 * @return array{0:string,1:string}
 */
function rbac_sod_remediation_canonical_pair(string $role_1, string $role_2): array
{
    $r1 = rbac_sod_normalize_role_slug($role_1);
    $r2 = rbac_sod_normalize_role_slug($role_2);
    if (strcmp($r1, $r2) > 0) {
        [$r1, $r2] = [$r2, $r1];
    }

    return [$r1, $r2];
}

function rbac_sod_remediation_pair_key(int $user_id, string $role_1, string $role_2): string
{
    [$r1, $r2] = rbac_sod_remediation_canonical_pair($role_1, $role_2);

    return "{$user_id}|{$r1}|{$r2}";
}

/**
 * Recent SoD violation log entries (audit trail; never deleted).
 *
 * @return list<array<string, mixed>>
 */
function rbac_sod_fetch_recent_violation_logs(int $limit = 25): array
{
    if (!rbac_sod_table_exists('rbac_sod_violations_log') || $limit <= 0) {
        return [];
    }

    try {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT id, user_id, role_1, role_2, action, enforced, actor_user_id, message, created_at
             FROM rbac_sod_violations_log
             ORDER BY created_at DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        return $rows;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * @return array<string, array<string, mixed>>
 */
function rbac_sod_remediation_fetch_map(bool $run_sla_batch = true): array
{
    if (!rbac_sod_table_exists('rbac_sod_remediation')) {
        return [];
    }

    if ($run_sla_batch) {
        rbac_sod_remediation_process_sla_batch();
    }

    try {
        $db = db_open();
        $stmt = $db->query(
            'SELECT r.*, u.name AS owner_name
             FROM rbac_sod_remediation r
             LEFT JOIN user u ON u.value = r.owner_user_id
             ORDER BY r.detected_at DESC, r.id DESC'
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        db_close($db);
    } catch (Throwable $e) {
        error_log('rbac_sod_remediation_fetch_map: ' . $e->getMessage());

        return [];
    }

    $map = [];
    foreach ($rows as $row) {
        $row['is_overdue'] = rbac_sod_remediation_is_overdue($row);
        $row['days_past_due'] = rbac_sod_remediation_days_past_due($row);
        $stored_level = (int) ($row['escalation_level'] ?? 0);
        $computed_level = rbac_sod_remediation_compute_escalation_level($row);
        $row['escalation_level'] = rbac_sod_remediation_has_escalation_column()
            ? $stored_level
            : $computed_level;
        if ($row['is_overdue'] && $computed_level > $row['escalation_level']) {
            $row['escalation_level'] = $computed_level;
        }
        $row['escalation_label'] = rbac_sod_remediation_escalation_label((int) $row['escalation_level']);
        $row = rbac_sod_remediation_enrich_escalation_owner($row);
        $key = rbac_sod_remediation_pair_key(
            (int) $row['user_id'],
            (string) $row['role_1'],
            (string) $row['role_2']
        );
        $map[$key] = $row;
    }

    return $map;
}

/**
 * Create or reopen remediation for a HIGH (non-baseline) violation. Never auto-resolves.
 */
function rbac_sod_remediation_ensure_high(
    int $user_id,
    string $role_1,
    string $role_2,
    string $severity = 'HIGH'
): ?int {
    if ($user_id <= 0 || $severity !== 'HIGH' || !rbac_sod_table_exists('rbac_sod_remediation')) {
        return null;
    }

    [$r1, $r2] = rbac_sod_remediation_canonical_pair($role_1, $role_2);
    $due = rbac_sod_remediation_default_due_date('HIGH');
    $esc_col = rbac_sod_remediation_has_escalation_column();

    try {
        $db = db_open();
        $sel = $db->prepare(
            'SELECT id, status, due_date FROM rbac_sod_remediation
             WHERE user_id = :uid AND role_1 = :r1 AND role_2 = :r2 LIMIT 1'
        );
        $sel->execute([':uid' => $user_id, ':r1' => $r1, ':r2' => $r2]);
        $existing = $sel->fetch(PDO::FETCH_ASSOC);

        if ($existing === false) {
            if ($esc_col) {
                $ins = $db->prepare(
                    'INSERT INTO rbac_sod_remediation
                     (user_id, role_1, role_2, detected_at, severity, status, due_date, escalation_level)
                     VALUES (:uid, :r1, :r2, NOW(), :sev, :st, :due, 0)'
                );
            } else {
                $ins = $db->prepare(
                    'INSERT INTO rbac_sod_remediation
                     (user_id, role_1, role_2, detected_at, severity, status, due_date)
                     VALUES (:uid, :r1, :r2, NOW(), :sev, :st, :due)'
                );
            }
            $ins->execute([
                ':uid' => $user_id,
                ':r1' => $r1,
                ':r2' => $r2,
                ':sev' => 'HIGH',
                ':st' => 'OPEN',
                ':due' => $due,
            ]);
            $id = (int) $db->lastInsertId();
            db_close($db);

            return $id > 0 ? $id : null;
        }

        if (($existing['status'] ?? '') === 'RESOLVED') {
            $due_reopen = rbac_sod_remediation_default_due_date('HIGH');
            if ($esc_col) {
                $upd = $db->prepare(
                    'UPDATE rbac_sod_remediation
                     SET status = :st, detected_at = NOW(), severity = :sev,
                         resolved_at = NULL, resolution_note = NULL,
                         due_date = :due, escalation_level = 0
                     WHERE id = :id'
                );
            } else {
                $upd = $db->prepare(
                    'UPDATE rbac_sod_remediation
                     SET status = :st, detected_at = NOW(), severity = :sev,
                         resolved_at = NULL, resolution_note = NULL,
                         due_date = :due
                     WHERE id = :id'
                );
            }
            $upd->execute([
                ':st' => 'OPEN',
                ':sev' => 'HIGH',
                ':due' => $due_reopen,
                ':id' => (int) $existing['id'],
            ]);
        } elseif (($existing['due_date'] ?? null) === null || ($existing['due_date'] ?? '') === '') {
            $db->prepare('UPDATE rbac_sod_remediation SET due_date = :due WHERE id = :id')
                ->execute([':due' => $due, ':id' => (int) $existing['id']]);
        }

        $id = (int) $existing['id'];
        db_close($db);
        rbac_sod_remediation_apply_sla_to_row(array_merge($existing, ['id' => $id, 'severity' => 'HIGH']));

        return $id;
    } catch (Throwable $e) {
        error_log('rbac_sod_remediation_ensure_high: ' . $e->getMessage());

        return null;
    }
}

/**
 * Ensure remediation rows exist for current HIGH non-baseline violations.
 *
 * @param list<array<string, mixed>> $violations
 */
function rbac_sod_remediation_sync_detected(array $violations): void
{
    foreach ($violations as $v) {
        $severity = (string) ($v['severity'] ?? 'HIGH');
        $is_baseline = (bool) ($v['is_baseline'] ?? false);
        if ($severity !== 'HIGH' || $is_baseline) {
            continue;
        }
        rbac_sod_remediation_ensure_high(
            (int) ($v['user_id'] ?? 0),
            (string) ($v['role_1'] ?? ''),
            (string) ($v['role_2'] ?? ''),
            'HIGH'
        );
    }
    rbac_sod_remediation_process_sla_batch();
}

/**
 * @param list<array<string, mixed>> $violations
 */
function rbac_sod_remediation_ensure_from_assignment_violations(array $violations): void
{
    foreach ($violations as $v) {
        if (($v['severity'] ?? '') !== 'HIGH' || ($v['is_baseline'] ?? false)) {
            continue;
        }
        rbac_sod_remediation_ensure_high(
            (int) ($v['user_id'] ?? 0),
            (string) ($v['role_1'] ?? ''),
            (string) ($v['role_2'] ?? ''),
            'HIGH'
        );
    }
}

/**
 * @return array{
 *   total_violations:int,
 *   high_open:int,
 *   overdue:int,
 *   resolved:int,
 *   overdue_high:int,
 *   overdue_total:int,
 *   escalated_total:int
 * }
 */
function rbac_sod_remediation_dashboard_stats(?array $violations = null): array
{
    $violations = $violations ?? rbac_detect_sod_violations(null);
    rbac_sod_remediation_sync_detected($violations);
    $rem_map = rbac_sod_remediation_fetch_map(false);

    $total = 0;
    $high_open = 0;
    $overdue = 0;
    $resolved = 0;
    foreach ($violations as $v) {
        $key = rbac_sod_remediation_pair_key(
            (int) $v['user_id'],
            (string) $v['role_1'],
            (string) $v['role_2']
        );
        $rem = $rem_map[$key] ?? null;
        $status = $rem['status'] ?? null;
        $is_resolved = $status === 'RESOLVED';

        if ($is_resolved) {
            $resolved++;
            continue;
        }

        $total++;
        $severity = (string) ($v['severity'] ?? 'HIGH');
        if ($rem !== null && ($rem['is_overdue'] ?? rbac_sod_remediation_is_overdue($rem))) {
            $overdue++;
        }

        if ($severity === 'HIGH' && in_array($status, RBAC_SOD_REMEDIATION_ACTIVE_STATUSES, true)) {
            $high_open++;
        } elseif ($severity === 'HIGH' && $rem === null) {
            $high_open++;
        }
    }

    $overdue_high = 0;
    $overdue_total = 0;
    $escalated_total = 0;
    foreach ($rem_map as $rem) {
        if (($rem['status'] ?? '') === 'RESOLVED') {
            continue;
        }
        if ($rem['is_overdue'] ?? rbac_sod_remediation_is_overdue($rem)) {
            $overdue_total++;
            if (($rem['severity'] ?? '') === 'HIGH') {
                $overdue_high++;
            }
        }
        if ((int) ($rem['escalation_level'] ?? 0) >= 1) {
            $escalated_total++;
        }
    }

    $esc_stats = rbac_sod_escalation_stats();

    return [
        'total_violations' => $total,
        'high_open' => $high_open,
        'overdue' => $overdue,
        'resolved' => $resolved,
        'overdue_high' => $overdue_high,
        'overdue_total' => $overdue_total,
        'escalated_total' => $escalated_total,
        'escalated_items_by_level' => $esc_stats['escalated_items_by_level'],
        'reassigned_count' => $esc_stats['reassigned_count'],
    ];
}

/**
 * @param array<string, mixed> $fields
 * @return array{success:bool, error:?string, remediation:?array}
 */
function rbac_sod_remediation_update(int $remediation_id, array $fields, int $actor_user_id): array
{
    if ($remediation_id <= 0 || !rbac_sod_table_exists('rbac_sod_remediation')) {
        return ['success' => false, 'error' => 'Remediation table not available', 'remediation' => null];
    }

    $status = isset($fields['status']) ? strtoupper(trim((string) $fields['status'])) : null;
    if ($status !== null && !in_array($status, RBAC_SOD_REMEDIATION_STATUSES, true)) {
        return ['success' => false, 'error' => 'Invalid status', 'remediation' => null];
    }

    $owner = isset($fields['owner_user_id']) ? (int) $fields['owner_user_id'] : null;
    if ($owner !== null && $owner <= 0) {
        $owner = null;
    }

    $due_date = isset($fields['due_date']) ? trim((string) $fields['due_date']) : null;
    if ($due_date === '') {
        $due_date = null;
    }
    if ($due_date !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $due_date)) {
        return ['success' => false, 'error' => 'Invalid due_date (use YYYY-MM-DD)', 'remediation' => null];
    }

    $note = isset($fields['resolution_note']) ? trim((string) $fields['resolution_note']) : null;

    try {
        $db = db_open();
        $sel = $db->prepare('SELECT * FROM rbac_sod_remediation WHERE id = :id LIMIT 1');
        $sel->execute([':id' => $remediation_id]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            db_close($db);

            return ['success' => false, 'error' => 'Remediation record not found', 'remediation' => null];
        }

        $new_status = $status ?? (string) $row['status'];
        $resolved_at = $row['resolved_at'];
        if ($new_status === 'RESOLVED') {
            $resolved_at = date('Y-m-d H:i:s');
        } elseif ($new_status !== 'RESOLVED' && ($row['status'] ?? '') === 'RESOLVED') {
            $resolved_at = null;
        }

        $stmt = $db->prepare(
            'UPDATE rbac_sod_remediation
             SET status = :st,
                 owner_user_id = :owner,
                 due_date = :due,
                 resolution_note = :note,
                 resolved_at = :resolved
             WHERE id = :id'
        );
        $stmt->execute([
            ':st' => $new_status,
            ':owner' => array_key_exists('owner_user_id', $fields) ? $owner : $row['owner_user_id'],
            ':due' => array_key_exists('due_date', $fields) ? $due_date : $row['due_date'],
            ':note' => array_key_exists('resolution_note', $fields) ? $note : $row['resolution_note'],
            ':resolved' => $resolved_at,
            ':id' => $remediation_id,
        ]);

        $sel->execute([':id' => $remediation_id]);
        $updated = $sel->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        if (is_array($updated)) {
            $updated = rbac_sod_remediation_enrich_escalation_owner($updated);
        }

        return ['success' => true, 'error' => null, 'remediation' => $updated ?: null];
    } catch (Throwable $e) {
        error_log('rbac_sod_remediation_update: ' . $e->getMessage());

        return ['success' => false, 'error' => $e->getMessage(), 'remediation' => null];
    }
}
