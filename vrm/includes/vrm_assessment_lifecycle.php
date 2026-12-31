<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Controlled VRM assessment status lifecycle.
 *
 * Legacy / Phase 9–10 flow (still supported):
 *   Draft → Assigned → Under_Review → Review_Completed → Pending_Approval → Approved → Signed
 *
 * Phase 11 Owner → TL → Reviewer → TL final:
 *   Draft → ASSIGNED_TO_TEAM_LEADER → IN_REVIEW → REVIEW_IN_PROGRESS
 *     → PENDING_TEAM_LEADER_APPROVAL → FINAL_APPROVED → (reopen) REVIEW_IN_PROGRESS
 *
 * Legacy 'Submitted' is treated as Pending_Approval for approval-engine compatibility.
 * Legacy 'Approved' remains equivalent to FINAL_APPROVED for approved-or-later checks.
 */

const VRM_STATUS_DRAFT = 'Draft';
const VRM_STATUS_ASSIGNED = 'Assigned';
/** Phase 11 — Owner assigned Team Leader (awaiting Send to TL). */
const VRM_STATUS_ASSIGNED_TO_TEAM_LEADER = 'ASSIGNED_TO_TEAM_LEADER';
const VRM_STATUS_UNDER_REVIEW = 'Under_Review';
/** Phase 11 — Owner sent to TL; TL may assign reviewer. */
const VRM_STATUS_IN_REVIEW = 'IN_REVIEW';
/** Phase 11 — Reviewer assigned / review in progress. */
const VRM_STATUS_REVIEW_IN_PROGRESS = 'REVIEW_IN_PROGRESS';
const VRM_STATUS_REVIEW_COMPLETED = 'Review_Completed';
const VRM_STATUS_PENDING_APPROVAL = 'Pending_Approval';
/** Phase 11 — Awaiting Team Leader final approval after reviewer submit. */
const VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL = 'PENDING_TEAM_LEADER_APPROVAL';
/** @deprecated Use VRM_STATUS_PENDING_APPROVAL for new writes */
const VRM_STATUS_SUBMITTED = 'Submitted';
const VRM_STATUS_APPROVED = 'Approved';
/** Phase 11 — Team Leader final approval. */
const VRM_STATUS_FINAL_APPROVED = 'FINAL_APPROVED';
const VRM_STATUS_REJECTED = 'Rejected';
const VRM_STATUS_SIGNED = 'Signed';

/**
 * Full ENUM membership for vendor_risk_assessments.status (Phase 11.1).
 *
 * @return list<string>
 */
function vrm_assessment_lifecycle_all_statuses(): array
{
    return [
        VRM_STATUS_DRAFT,
        VRM_STATUS_ASSIGNED,
        VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
        VRM_STATUS_UNDER_REVIEW,
        VRM_STATUS_IN_REVIEW,
        VRM_STATUS_REVIEW_IN_PROGRESS,
        VRM_STATUS_REVIEW_COMPLETED,
        VRM_STATUS_PENDING_APPROVAL,
        VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
        VRM_STATUS_SUBMITTED,
        VRM_STATUS_APPROVED,
        VRM_STATUS_FINAL_APPROVED,
        VRM_STATUS_REJECTED,
        VRM_STATUS_SIGNED,
    ];
}

/**
 * SQL fragment for MODIFY COLUMN status ENUM(...) — keep in sync with all_statuses().
 */
function vrm_assessment_lifecycle_status_enum_ddl(): string
{
    return "ENUM(
        'Draft',
        'Assigned',
        'ASSIGNED_TO_TEAM_LEADER',
        'Under_Review',
        'IN_REVIEW',
        'REVIEW_IN_PROGRESS',
        'Review_Completed',
        'Pending_Approval',
        'PENDING_TEAM_LEADER_APPROVAL',
        'Submitted',
        'Approved',
        'FINAL_APPROVED',
        'Rejected',
        'Signed'
    ) DEFAULT 'Draft'";
}

/**
 * Statuses awaiting approval (legacy + Phase 11 TL final).
 *
 * @return list<string>
 */
function vrm_assessment_pending_approval_statuses(): array
{
    return [
        VRM_STATUS_PENDING_APPROVAL,
        VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
        VRM_STATUS_SUBMITTED,
    ];
}

function vrm_assessment_is_pending_approval_status(string $status): bool
{
    return in_array($status, vrm_assessment_pending_approval_statuses(), true);
}

function vrm_assessment_is_locked_status(string $status): bool
{
    return $status === VRM_STATUS_SIGNED;
}

function vrm_assessment_is_approved_or_later(string $status): bool
{
    return in_array($status, [VRM_STATUS_APPROVED, VRM_STATUS_FINAL_APPROVED, VRM_STATUS_SIGNED], true);
}

/**
 * Creator/coordinator may edit risk items only in Draft.
 * Assigned reviewer may edit while Under_Review / IN_REVIEW / Assigned / ASSIGNED_TO_TEAM_LEADER
 * (RBAC still requires assignment for non-Draft).
 */
function vrm_assessment_status_allows_item_edit(string $status): bool
{
    return in_array($status, [
        VRM_STATUS_DRAFT,
        VRM_STATUS_UNDER_REVIEW,
        VRM_STATUS_IN_REVIEW,
        VRM_STATUS_REVIEW_IN_PROGRESS,
        VRM_STATUS_ASSIGNED,
        VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
    ], true);
}

/**
 * Ensure ENUM includes full lifecycle set including Phase 11 statuses (idempotent).
 */
function vrm_ensure_assessment_lifecycle_status_enum(): bool
{
    static $done = false;
    if ($done) {
        return true;
    }

    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }
    if (!function_exists('table_exists') || !table_exists('vendor_risk_assessments')) {
        return false;
    }

    try {
        $db = db_open();
        $stmt = $db->query("SHOW COLUMNS FROM vendor_risk_assessments LIKE 'status'");
        $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        $type = strtolower((string) ($col['Type'] ?? ''));

        $needed = [
            'assigned',
            'under_review',
            'review_completed',
            'pending_approval',
            'assigned_to_team_leader',
            'in_review',
            'pending_team_leader_approval',
            'final_approved',
            'signed',
        ];
        $missing = false;
        foreach ($needed as $token) {
            if ($type === '' || !str_contains($type, $token)) {
                $missing = true;
                break;
            }
        }

        if ($missing) {
            $db->exec(
                'ALTER TABLE vendor_risk_assessments
                 MODIFY COLUMN status ' . vrm_assessment_lifecycle_status_enum_ddl()
            );
        }

        db_close($db);
        $done = true;

        return true;
    } catch (Throwable $e) {
        error_log('[VRM LIFECYCLE] status enum ensure failed: ' . $e->getMessage());

        return false;
    }
}

/**
 * SQL IN-list for pending approval statuses (safe literals).
 */
function vrm_sql_pending_approval_status_in(string $alias = 'a'): string
{
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias);

    return "{$a}.status IN ('Pending_Approval','PENDING_TEAM_LEADER_APPROVAL','Submitted')";
}

/**
 * Set assessment status with optional allowed-from guard.
 *
 * @param list<string>|null $from_statuses null = any known status
 */
function vrm_assessment_set_status(
    mysqli $db,
    int $assessment_id,
    string $to_status,
    ?array $from_statuses = null
): bool {
    if ($assessment_id <= 0 || !in_array($to_status, vrm_assessment_lifecycle_all_statuses(), true)) {
        return false;
    }

    vrm_ensure_assessment_lifecycle_status_enum();

    if ($from_statuses === null) {
        $stmt = mysqli_prepare(
            $db,
            'UPDATE vendor_risk_assessments
             SET status = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 'si', $to_status, $assessment_id);
    } else {
        $safe = [];
        foreach ($from_statuses as $st) {
            $st = (string) $st;
            if (in_array($st, vrm_assessment_lifecycle_all_statuses(), true)) {
                $safe[] = "'" . $st . "'";
            }
        }
        if ($safe === []) {
            return false;
        }
        $in = implode(',', $safe);
        $stmt = mysqli_prepare(
            $db,
            "UPDATE vendor_risk_assessments
             SET status = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status IN ({$in})"
        );
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 'si', $to_status, $assessment_id);
    }

    $ok = mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0;
    mysqli_stmt_close($stmt);

    return $ok;
}

/**
 * Whether assessment has an active TEAM_LEADER assignment (Phase 11 path signal).
 */
function vrm_lifecycle_has_active_team_leader(mysqli $db, int $assessment_id): bool
{
    if ($assessment_id <= 0) {
        return false;
    }

    $stmt = mysqli_prepare(
        $db,
        "SELECT 1 FROM vrm_assessment_assignments
         WHERE assessment_id = ?
           AND assigned_role = 'TEAM_LEADER'
           AND status IN ('ASSIGNED', 'ACCEPTED', 'IN_PROGRESS')
         LIMIT 1"
    );
    if ($stmt === false) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $ok = $res && mysqli_fetch_row($res) !== null;
    mysqli_stmt_close($stmt);

    return $ok;
}

/**
 * Advance lifecycle when assignments change (never overwrite Approved/Signed/Rejected/Pending).
 * Phase 11.1: legacy transitions only — new status wiring lands in 11.3+.
 */
function vrm_lifecycle_on_assignment_change(mysqli $db, int $assessment_id, string $event): void
{
    if ($assessment_id <= 0) {
        return;
    }

    vrm_ensure_assessment_lifecycle_status_enum();

    $stmt = mysqli_prepare($db, 'SELECT status FROM vendor_risk_assessments WHERE id = ? LIMIT 1');
    if ($stmt === false) {
        return;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    $current = (string) ($row['status'] ?? '');

    // Phase 11.5 — allow TL return from PENDING_TEAM_LEADER_APPROVAL → REVIEW_IN_PROGRESS.
    $allow_pending_return = ($event === 'review_returned'
        && $current === VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL);

    if (vrm_assessment_is_locked_status($current)
        || vrm_assessment_is_approved_or_later($current)
        || $current === VRM_STATUS_REJECTED
        || (vrm_assessment_is_pending_approval_status($current) && !$allow_pending_return)
    ) {
        return;
    }

    $has_tl = vrm_lifecycle_has_active_team_leader($db, $assessment_id);

    switch ($event) {
        case 'team_leader_assigned':
            // Owner assigns TL → ASSIGNED_TO_TEAM_LEADER (Phase 11).
            if (in_array($current, [VRM_STATUS_DRAFT, VRM_STATUS_ASSIGNED, VRM_STATUS_REVIEW_COMPLETED], true)) {
                vrm_assessment_set_status($db, $assessment_id, VRM_STATUS_ASSIGNED_TO_TEAM_LEADER, [
                    VRM_STATUS_DRAFT,
                    VRM_STATUS_ASSIGNED,
                    VRM_STATUS_REVIEW_COMPLETED,
                ]);
            }
            break;

        case 'reviewer_assigned':
            // TL assigns reviewer → REVIEW_IN_PROGRESS.
            if ($has_tl && in_array($current, [
                VRM_STATUS_IN_REVIEW,
                VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
                VRM_STATUS_REVIEW_IN_PROGRESS,
                VRM_STATUS_ASSIGNED,
                VRM_STATUS_UNDER_REVIEW,
            ], true)) {
                vrm_assessment_set_status($db, $assessment_id, VRM_STATUS_REVIEW_IN_PROGRESS, [
                    VRM_STATUS_IN_REVIEW,
                    VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
                    VRM_STATUS_REVIEW_IN_PROGRESS,
                    VRM_STATUS_ASSIGNED,
                    VRM_STATUS_UNDER_REVIEW,
                ]);
            }
            break;

        case 'review_started':
            // Keep REVIEW_IN_PROGRESS; legacy without TL → Under_Review.
            if ($current === VRM_STATUS_REVIEW_IN_PROGRESS) {
                break;
            }
            if ($has_tl || in_array($current, [
                VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
                VRM_STATUS_IN_REVIEW,
                VRM_STATUS_REVIEW_IN_PROGRESS,
            ], true)) {
                vrm_assessment_set_status($db, $assessment_id, VRM_STATUS_REVIEW_IN_PROGRESS, [
                    VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
                    VRM_STATUS_IN_REVIEW,
                    VRM_STATUS_REVIEW_IN_PROGRESS,
                    VRM_STATUS_ASSIGNED,
                    VRM_STATUS_UNDER_REVIEW,
                    VRM_STATUS_DRAFT,
                ]);
            } else {
                vrm_assessment_set_status($db, $assessment_id, VRM_STATUS_UNDER_REVIEW, [
                    VRM_STATUS_DRAFT,
                    VRM_STATUS_ASSIGNED,
                    VRM_STATUS_UNDER_REVIEW,
                    VRM_STATUS_REVIEW_COMPLETED,
                ]);
            }
            break;

        case 'review_completed':
            // Phase 11: REVIEW_IN_PROGRESS / IN_REVIEW → PENDING_TEAM_LEADER_APPROVAL.
            if ($has_tl || in_array($current, [
                VRM_STATUS_REVIEW_IN_PROGRESS,
                VRM_STATUS_IN_REVIEW,
                VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
            ], true)) {
                vrm_assessment_set_status($db, $assessment_id, VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL, [
                    VRM_STATUS_REVIEW_IN_PROGRESS,
                    VRM_STATUS_IN_REVIEW,
                    VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
                    VRM_STATUS_UNDER_REVIEW,
                    VRM_STATUS_ASSIGNED,
                    VRM_STATUS_REVIEW_COMPLETED,
                ]);
            } else {
                vrm_assessment_set_status($db, $assessment_id, VRM_STATUS_REVIEW_COMPLETED, [
                    VRM_STATUS_UNDER_REVIEW,
                    VRM_STATUS_IN_REVIEW,
                    VRM_STATUS_REVIEW_IN_PROGRESS,
                    VRM_STATUS_ASSIGNED,
                    VRM_STATUS_REVIEW_COMPLETED,
                ]);
            }
            break;

        case 'review_returned':
            // Phase 11 return → REVIEW_IN_PROGRESS; legacy → Assigned.
            if (in_array($current, [
                VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
                VRM_STATUS_IN_REVIEW,
                VRM_STATUS_REVIEW_IN_PROGRESS,
            ], true)) {
                vrm_assessment_set_status($db, $assessment_id, VRM_STATUS_REVIEW_IN_PROGRESS, [
                    VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL,
                    VRM_STATUS_IN_REVIEW,
                    VRM_STATUS_REVIEW_IN_PROGRESS,
                    VRM_STATUS_UNDER_REVIEW,
                    VRM_STATUS_REVIEW_COMPLETED,
                    VRM_STATUS_ASSIGNED,
                ]);
            } else {
                vrm_assessment_set_status($db, $assessment_id, VRM_STATUS_ASSIGNED, [
                    VRM_STATUS_UNDER_REVIEW,
                    VRM_STATUS_IN_REVIEW,
                    VRM_STATUS_REVIEW_IN_PROGRESS,
                    VRM_STATUS_REVIEW_COMPLETED,
                    VRM_STATUS_ASSIGNED,
                ]);
            }
            break;

        default:
            break;
    }
}

/**
 * Count risk items linked to an assessment (vendor_risk_items.assessment_id).
 */
function vrm_assessment_risk_item_count(mysqli $db, int $assessment_id): int
{
    if ($assessment_id <= 0) {
        return 0;
    }
    $stmt = mysqli_prepare($db, 'SELECT COUNT(*) AS c FROM vendor_risk_items WHERE assessment_id = ?');
    if ($stmt === false) {
        return 0;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return (int) ($row['c'] ?? 0);
}
