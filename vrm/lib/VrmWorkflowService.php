<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Phase 12.1 — Central VRM assessment workflow state machine.
 *
 * Canonical flow:
 *   Draft → ASSIGNED_TO_TEAM_LEADER → IN_REVIEW → REVIEW_IN_PROGRESS
 *     → PENDING_TEAM_LEADER_APPROVAL → FINAL_APPROVED → (reopen) → REVIEW_IN_PROGRESS
 */

require_once(realpath(__DIR__ . '/../includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_assignment_workflow.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_assessment_lifecycle.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_assessment_versioning.php'));

final class VrmWorkflowService
{
    public const ACTION_ASSIGN_TEAM_LEADER = 'assign_team_leader';
    public const ACTION_SEND_TO_TEAM_LEADER = 'send_to_team_leader';
    public const ACTION_ASSIGN_REVIEWER = 'assign_reviewer';
    public const ACTION_SUBMIT_REVIEW = 'submit_review';
    public const ACTION_APPROVE = 'approve';
    public const ACTION_REOPEN = 'reopen';

    /** @var list<string> */
    public const ACTIONS = [
        self::ACTION_ASSIGN_TEAM_LEADER,
        self::ACTION_SEND_TO_TEAM_LEADER,
        self::ACTION_ASSIGN_REVIEWER,
        self::ACTION_SUBMIT_REVIEW,
        self::ACTION_APPROVE,
        self::ACTION_REOPEN,
    ];

    /**
     * @param array<string, mixed> $assessment
     * @param array<string, mixed> $payload
     * @return array{
     *   success: bool,
     *   from_status?: string,
     *   to_status?: string|null,
     *   error?: string,
     *   code?: int,
     *   action?: string,
     *   assignment?: array<string, mixed>,
     *   assignment_id?: int,
     *   team_leader_user_id?: int,
     *   data?: mixed
     * }
     */
    public static function transition(
        mysqli $db,
        array $assessment,
        string $action,
        int $userId,
        array $payload = []
    ): array {
        self::ensureLogsTable($db);

        $assessmentId = (int) ($assessment['id'] ?? 0);
        $fromStatus = (string) ($assessment['status'] ?? '');
        $action = trim($action);

        try {
            if ($assessmentId <= 0 || $userId <= 0) {
                return self::fail($db, $assessmentId, $action, $userId, $fromStatus, 'Invalid parameters', 400);
            }
            if (!in_array($action, self::ACTIONS, true)) {
                return self::fail($db, $assessmentId, $action, $userId, $fromStatus, 'Unknown workflow action', 400);
            }

            // Fresh status from DB (avoid stale page context).
            $ctx = vrm_assessment_load_context($db, $assessmentId);
            if ($ctx === null) {
                return self::fail($db, $assessmentId, $action, $userId, $fromStatus, 'Assessment not found', 404);
            }
            $fromStatus = (string) ($ctx['status'] ?? '');

            // Hard guard: submit_review only from REVIEW_IN_PROGRESS.
            if ($action === self::ACTION_SUBMIT_REVIEW && $fromStatus !== VRM_STATUS_REVIEW_IN_PROGRESS) {
                throw new RuntimeException('Invalid state for submit_review');
            }

            $gate = self::validateTransition($db, $ctx, $action, $userId, $payload);
            if (empty($gate['success'])) {
                return self::fail(
                    $db,
                    $assessmentId,
                    $action,
                    $userId,
                    $fromStatus,
                    (string) ($gate['error'] ?? 'Forbidden'),
                    (int) ($gate['code'] ?? 403)
                );
            }

            $expectedTo = (string) ($gate['to_status'] ?? '');

            $result = self::executeAction($db, $ctx, $action, $userId, $payload);

            if (empty($result['success'])) {
                return self::fail(
                    $db,
                    $assessmentId,
                    $action,
                    $userId,
                    $fromStatus,
                    (string) ($result['error'] ?? 'Workflow action failed'),
                    (int) ($result['code'] ?? 400)
                );
            }

            $actualTo = self::readStatus($db, $assessmentId);
            if ($expectedTo !== '' && $actualTo !== $expectedTo) {
                // Hard guarantee: Send must land on IN_REVIEW; others must match map.
                error_log('[VRM WORKFLOW] status mismatch after ' . $action . ' aid=' . $assessmentId
                    . ' expected=' . $expectedTo . ' actual=' . $actualTo);

                return self::fail(
                    $db,
                    $assessmentId,
                    $action,
                    $userId,
                    $fromStatus,
                    'Workflow status mismatch: expected ' . $expectedTo . ', got ' . $actualTo,
                    500
                );
            }

            $meta = self::buildLogMetadata($action, $payload, $result);
            self::log($db, $assessmentId, $action, $fromStatus, $actualTo, $userId, $meta);

            $out = [
                'success' => true,
                'action' => $action,
                'from_status' => $fromStatus,
                'to_status' => $actualTo,
            ];
            foreach (['assignment', 'assignment_id', 'team_leader_user_id', 'data', 'new_status', 'step'] as $k) {
                if (array_key_exists($k, $result)) {
                    $out[$k] = $result[$k];
                }
            }

            if (!empty($payload['send_email']) && in_array($action, [
                self::ACTION_ASSIGN_TEAM_LEADER,
                self::ACTION_SEND_TO_TEAM_LEADER,
                self::ACTION_ASSIGN_REVIEWER,
                self::ACTION_SUBMIT_REVIEW,
                self::ACTION_APPROVE,
            ], true)) {
                require_once(realpath(__DIR__ . '/../includes/vrm_workflow_mail.php'));
                VrmWorkflowMailService::sendForAction($db, $action, $assessmentId, $userId, $payload, $out);
            }

            return $out;
        } catch (RuntimeException $e) {
            return self::fail($db, $assessmentId, $action, $userId, $fromStatus, $e->getMessage(), 400);
        }
    }

    /**
     * Actions the current user may perform right now (status + role).
     *
     * @param array<string, mixed> $assessment
     * @return list<string>
     */
    public static function allowedActions(mysqli $db, array $assessment, int $userId): array
    {
        $allowed = [];
        $status = (string) ($assessment['status'] ?? '');
        foreach (self::ACTIONS as $action) {
            // Skip reopen RBAC probe unless status can reopen (avoids noisy denial logs).
            if ($action === self::ACTION_REOPEN
                && !in_array($status, [VRM_STATUS_FINAL_APPROVED, VRM_STATUS_APPROVED], true)
            ) {
                continue;
            }
            // Preview: status + actor role only (no assignee eligibility).
            $gate = self::validateActorAndStatus($db, $assessment, $action, $userId);
            if (!empty($gate['success'])) {
                $allowed[] = $action;
            }
        }

        return $allowed;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function recentLogs(mysqli $db, int $assessmentId, int $limit = 5): array
    {
        self::ensureLogsTable($db);
        $limit = max(1, min(50, $limit));
        $stmt = mysqli_prepare(
            $db,
            "SELECT id, assessment_id, action, from_status, to_status, user_id, created_at
             FROM vrm_workflow_logs
             WHERE assessment_id = ?
             ORDER BY id DESC
             LIMIT {$limit}"
        );
        if ($stmt === false) {
            return [];
        }
        mysqli_stmt_bind_param($stmt, 'i', $assessmentId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $rows = [];
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $rows[] = $row;
            }
        }
        mysqli_stmt_close($stmt);

        return $rows;
    }

    public static function ensureLogsTable(mysqli $db): bool
    {
        // Avoid vrm_table_exists() static cache (false before create sticks after CREATE).
        $q = mysqli_query($db, "SHOW TABLES LIKE 'vrm_workflow_logs'");
        if ($q && mysqli_num_rows($q) > 0) {
            return true;
        }

        $sqlFile = realpath(__DIR__ . '/../../database/migrations/048_vrm_workflow_logs.sql');
        if ($sqlFile && is_readable($sqlFile)) {
            $sql = file_get_contents($sqlFile);
            if ($sql !== false && trim($sql) !== '') {
                mysqli_query($db, $sql);
            }
        } else {
            mysqli_query(
                $db,
                "CREATE TABLE IF NOT EXISTS vrm_workflow_logs (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    assessment_id INT NOT NULL,
                    action VARCHAR(64) NOT NULL,
                    from_status VARCHAR(64) NULL DEFAULT NULL,
                    to_status VARCHAR(64) NULL DEFAULT NULL,
                    user_id INT NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_vrm_wf_logs_assessment_id (assessment_id),
                    KEY idx_vrm_wf_logs_created_at (created_at),
                    KEY idx_vrm_wf_logs_action (action)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        }

        $q2 = mysqli_query($db, "SHOW TABLES LIKE 'vrm_workflow_logs'");

        return $q2 && mysqli_num_rows($q2) > 0;
    }

    /**
     * @param array<string, mixed> $assessment
     * @param array<string, mixed> $payload
     * @return array{success: bool, to_status?: string, error?: string, code?: int}
     */
    private static function validateTransition(
        mysqli $db,
        array $assessment,
        string $action,
        int $userId,
        array $payload
    ): array {
        $base = self::validateActorAndStatus($db, $assessment, $action, $userId);
        if (empty($base['success'])) {
            return $base;
        }

        // Assignee checks (skip dummy preview user_id=1 when _preview).
        if (!empty($payload['_preview'])) {
            return $base;
        }

        if ($action === self::ACTION_ASSIGN_TEAM_LEADER || $action === self::ACTION_ASSIGN_REVIEWER) {
            $assignee = (int) ($payload['user_id'] ?? $payload['assigned_user_id'] ?? 0);
            if ($assignee <= 0) {
                return ['success' => false, 'error' => 'user_id is required', 'code' => 400];
            }
            if ($action === self::ACTION_ASSIGN_REVIEWER) {
                $gate = vrm_can_assign_reviewer($db, $userId, $assessment, $assignee);
                if (empty($gate['success'])) {
                    return [
                        'success' => false,
                        'error' => (string) ($gate['error'] ?? 'Forbidden'),
                        'code' => (int) ($gate['code'] ?? 403),
                    ];
                }
            } elseif ($action === self::ACTION_ASSIGN_TEAM_LEADER) {
                if (!vrm_assignment_user_in_assessment_team_scope($db, $assignee, $assessment)) {
                    return [
                        'success' => false,
                        'error' => 'Assignee must belong to the assessment risk team',
                        'code' => 403,
                    ];
                }
            }
        }

        return $base;
    }

    /**
     * Status + actor role only (no assignee eligibility).
     *
     * @param array<string, mixed> $assessment
     * @return array{success: bool, to_status?: string, error?: string, code?: int}
     */
    private static function validateActorAndStatus(
        mysqli $db,
        array $assessment,
        string $action,
        int $userId
    ): array {
        $status = (string) ($assessment['status'] ?? '');
        $assessmentId = (int) ($assessment['id'] ?? 0);

        switch ($action) {
            case self::ACTION_ASSIGN_TEAM_LEADER:
                if (!in_array($status, [VRM_STATUS_DRAFT, VRM_STATUS_ASSIGNED], true)) {
                    return [
                        'success' => false,
                        'error' => 'Team Leader can only be assigned from Draft/Assigned',
                        'code' => 400,
                    ];
                }
                if (!rbac_can_assign_vrm_team_leader($userId, $assessment)) {
                    return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
                }
                if (vrm_assessment_risk_item_count($db, $assessmentId) <= 0) {
                    return [
                        'success' => false,
                        'error' => 'Add at least one risk item before assigning a Team Leader',
                        'code' => 400,
                    ];
                }

                return ['success' => true, 'to_status' => VRM_STATUS_ASSIGNED_TO_TEAM_LEADER];

            case self::ACTION_SEND_TO_TEAM_LEADER:
                $allowedFrom = [
                    VRM_STATUS_ASSIGNED_TO_TEAM_LEADER,
                    VRM_STATUS_DRAFT,
                    VRM_STATUS_ASSIGNED,
                ];
                if (!in_array($status, $allowedFrom, true)) {
                    return [
                        'success' => false,
                        'error' => 'Assessment cannot be sent to Team Leader from status ' . $status,
                        'code' => 400,
                    ];
                }
                if (!rbac_can_send_to_vrm_team_leader($userId, $assessment)) {
                    return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
                }
                if (vrm_get_active_assignment($db, $assessmentId, VRM_ASSIGN_ROLE_TEAM_LEADER) === null) {
                    return [
                        'success' => false,
                        'error' => 'Assign a Team Leader before sending to Team Leader',
                        'code' => 400,
                    ];
                }

                return ['success' => true, 'to_status' => VRM_STATUS_IN_REVIEW];

            case self::ACTION_ASSIGN_REVIEWER:
                // RBAC before status — no status oracle for unauthorized actors.
                if (!rbac_can_assign_vrm_reviewer($userId, $assessment)) {
                    return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
                }
                if (!in_array($status, [VRM_STATUS_IN_REVIEW, VRM_STATUS_REVIEW_IN_PROGRESS], true)) {
                    return [
                        'success' => false,
                        'error' => 'Reviewer can only be assigned when status is IN_REVIEW or REVIEW_IN_PROGRESS',
                        'code' => 400,
                    ];
                }

                return ['success' => true, 'to_status' => VRM_STATUS_REVIEW_IN_PROGRESS];

            case self::ACTION_SUBMIT_REVIEW:
                if ($status !== VRM_STATUS_REVIEW_IN_PROGRESS) {
                    return [
                        'success' => false,
                        'error' => 'Invalid state for submit_review',
                        'code' => 400,
                    ];
                }
                if (!rbac_can_review_vrm_assessment($userId, $assessment)
                    || !vrm_actor_is_active_reviewer($db, $userId, $assessmentId)
                ) {
                    return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
                }

                return ['success' => true, 'to_status' => VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL];

            case self::ACTION_APPROVE:
                if (!rbac_can_vrm_review_approval($userId, $assessment)
                    || !vrm_actor_is_active_team_leader($db, $userId, $assessmentId)
                ) {
                    return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
                }
                if ($status !== VRM_STATUS_PENDING_TEAM_LEADER_APPROVAL) {
                    return [
                        'success' => false,
                        'error' => 'Assessment is not awaiting Team Leader approval',
                        'code' => 400,
                    ];
                }

                return ['success' => true, 'to_status' => VRM_STATUS_FINAL_APPROVED];

            case self::ACTION_REOPEN:
                // rbac_can_reopen also checks FINAL_APPROVED — call it first for role denial.
                if (!rbac_can_reopen_vrm_assessment($userId, $assessment)) {
                    // Distinguish role vs status for clearer errors.
                    if (!in_array($status, [VRM_STATUS_FINAL_APPROVED, VRM_STATUS_APPROVED], true)) {
                        return [
                            'success' => false,
                            'error' => 'Only FINAL_APPROVED assessments can be reopened',
                            'code' => 400,
                        ];
                    }

                    return ['success' => false, 'error' => 'Forbidden', 'code' => 403];
                }

                return ['success' => true, 'to_status' => VRM_STATUS_REVIEW_IN_PROGRESS];
        }

        return ['success' => false, 'error' => 'Unknown workflow action', 'code' => 400];
    }

    /**
     * @param array<string, mixed> $assessment
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function executeAction(
        mysqli $db,
        array $assessment,
        string $action,
        int $userId,
        array $payload
    ): array {
        $assessmentId = (int) ($assessment['id'] ?? 0);
        $notes = isset($payload['notes']) ? (string) $payload['notes'] : null;
        $comment = isset($payload['comment']) ? (string) $payload['comment'] : $notes;
        $assignee = (int) ($payload['user_id'] ?? $payload['assigned_user_id'] ?? 0);

        return match ($action) {
            self::ACTION_ASSIGN_TEAM_LEADER => vrm_assign_team_leader(
                $db,
                $assessmentId,
                $assignee,
                $userId,
                $notes
            ),
            self::ACTION_SEND_TO_TEAM_LEADER => vrm_send_to_team_leader(
                $db,
                $assessmentId,
                $userId,
                $notes
            ),
            self::ACTION_ASSIGN_REVIEWER => vrm_assign_reviewer(
                $db,
                $assessmentId,
                $assignee,
                $userId,
                $notes
            ),
            self::ACTION_SUBMIT_REVIEW => vrm_complete_review(
                $db,
                $assessmentId,
                $userId,
                $notes
            ),
            self::ACTION_APPROVE => vrm_team_leader_final_approve(
                $db,
                $assessmentId,
                $userId,
                $comment
            ),
            self::ACTION_REOPEN => vrm_reopen_assessment(
                $db,
                $assessmentId,
                $userId,
                $notes
            ),
            default => ['success' => false, 'error' => 'Unknown workflow action', 'code' => 400],
        };
    }

    private static function readStatus(mysqli $db, int $assessmentId): string
    {
        $stmt = mysqli_prepare($db, 'SELECT status FROM vendor_risk_assessments WHERE id = ? LIMIT 1');
        if ($stmt === false) {
            return '';
        }
        mysqli_stmt_bind_param($stmt, 'i', $assessmentId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);

        return (string) ($row['status'] ?? '');
    }

    /**
     * @return array{success: false, error: string, code: int, from_status: string, to_status: null, action: string}
     */
    private static function fail(
        mysqli $db,
        int $assessmentId,
        string $action,
        int $userId,
        string $fromStatus,
        string $error,
        int $code
    ): array {
        if ($assessmentId > 0 && $userId > 0 && $action !== '') {
            self::log($db, $assessmentId, $action, $fromStatus, null, $userId);
        }

        return [
            'success' => false,
            'error' => $error,
            'code' => $code,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => null,
        ];
    }

    /**
     * Observability-only metadata for timeline UI (does not affect transitions).
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $result
     * @return array<string, mixed>|null
     */
    private static function buildLogMetadata(string $action, array $payload, array $result): ?array
    {
        $meta = [];
        $assignee = (int) ($payload['user_id'] ?? $payload['assigned_user_id'] ?? 0);
        $notes = isset($payload['notes']) ? trim((string) $payload['notes']) : '';
        $comment = isset($payload['comment']) ? trim((string) $payload['comment']) : '';

        if ($action === self::ACTION_ASSIGN_TEAM_LEADER && $assignee > 0) {
            $meta['team_leader_user_id'] = $assignee;
            $meta['assignee_user_id'] = $assignee;
        }
        if ($action === self::ACTION_ASSIGN_REVIEWER && $assignee > 0) {
            $meta['reviewer_user_id'] = $assignee;
            $meta['assignee_user_id'] = $assignee;
        }
        if ($action === self::ACTION_SEND_TO_TEAM_LEADER) {
            $tl = (int) ($result['team_leader_user_id'] ?? 0);
            if ($tl > 0) {
                $meta['team_leader_user_id'] = $tl;
            }
        }
        if ($action === self::ACTION_REOPEN && $notes !== '') {
            $meta['reason'] = $notes;
            $meta['notes'] = $notes;
        }
        if ($notes !== '' && $action !== self::ACTION_REOPEN) {
            $meta['notes'] = $notes;
        }
        if ($comment !== '') {
            $meta['comment'] = $comment;
        }

        return $meta === [] ? null : $meta;
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    public static function logEmailSent(
        mysqli $db,
        int $assessmentId,
        int $actorUserId,
        string $parentAction,
        ?array $metadata = null
    ): void {
        $meta = is_array($metadata) ? $metadata : [];
        $meta['parent_action'] = $parentAction;
        self::log($db, $assessmentId, 'email_sent', null, null, $actorUserId, $meta);
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    private static function log(
        mysqli $db,
        int $assessmentId,
        string $action,
        ?string $fromStatus,
        ?string $toStatus,
        int $userId,
        ?array $metadata = null
    ): void {
        self::ensureLogsTable($db);
        if (function_exists('vrm_workflow_logs_schema_ready')) {
            vrm_workflow_logs_schema_ready($db);
        }

        $from = $fromStatus !== null && $fromStatus !== '' ? $fromStatus : null;
        $to = $toStatus !== null && $toStatus !== '' ? $toStatus : null;
        $metaJson = null;
        if ($metadata !== null && $metadata !== []) {
            $encoded = json_encode($metadata, JSON_UNESCAPED_UNICODE);
            $metaJson = $encoded !== false ? $encoded : null;
        }
        $hasMeta = false;
        if (function_exists('vrm_workflow_logs_has_metadata_column')) {
            $hasMeta = vrm_workflow_logs_has_metadata_column($db);
        } else {
            $mq = mysqli_query($db, "SHOW COLUMNS FROM vrm_workflow_logs LIKE 'metadata'");
            $hasMeta = $mq && mysqli_num_rows($mq) > 0;
        }

        if ($hasMeta) {
            $stmt = mysqli_prepare(
                $db,
                'INSERT INTO vrm_workflow_logs
                    (assessment_id, action, from_status, to_status, user_id, metadata, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
            );
            if ($stmt === false) {
                return;
            }
            mysqli_stmt_bind_param(
                $stmt,
                'isssis',
                $assessmentId,
                $action,
                $from,
                $to,
                $userId,
                $metaJson
            );
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            return;
        }

        $stmt = mysqli_prepare(
            $db,
            'INSERT INTO vrm_workflow_logs (assessment_id, action, from_status, to_status, user_id, created_at)
             VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
        );
        if ($stmt === false) {
            return;
        }
        mysqli_stmt_bind_param($stmt, 'isssi', $assessmentId, $action, $from, $to, $userId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}
