<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Review Cycle evidence retention service (G4-R Package 1 / F-G4-01).
 *
 * - Archive snapshots, cycle metadata, logs, and approvals before destructive
 *   Review Cycle deletion, in one transaction with locking and verification.
 * - Approved -> Draft (D2) is non-destructive: snapshots are untouched, and
 *   the status change plus audit event are atomic.
 */

if (!function_exists('rc_retention_assert_ready')) {
    function rc_retention_assert_ready(PDO $db): void
    {
        $requiredTables = [
            'risk_review_snapshot_archive',
            'review_cycle_archive_operation',
            'risk_review_cycle_archive',
            'risk_review_cycle_log_archive',
            'review_cycle_risk_approval_archive',
        ];
        foreach ($requiredTables as $table) {
            $stmt = $db->prepare("
                SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = :t
            ");
            $stmt->execute([':t' => $table]);
            if ((int) $stmt->fetchColumn() !== 1) {
                throw new RuntimeException('Review cycle retention schema is not ready (missing ' . $table . '; apply migration 141).');
            }
        }
        foreach (['operation_id', 'previous_status', 'new_status'] as $column) {
            $stmt = $db->prepare("
                SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = 'risk_review_cycle_logs' AND column_name = :c
            ");
            $stmt->execute([':c' => $column]);
            if ((int) $stmt->fetchColumn() !== 1) {
                throw new RuntimeException('Review cycle retention schema is not ready (risk_review_cycle_logs.' . $column . ' missing; apply migration 141).');
            }
        }
    }
}

if (!function_exists('rc_retention_new_operation_id')) {
    function rc_retention_new_operation_id(): string
    {
        return bin2hex(random_bytes(16));
    }
}

if (!function_exists('rc_retention_user_info')) {
    function rc_retention_user_info(PDO $db, int $actorId): array
    {
        $username = 'Unknown';
        $role = '';
        if ($actorId > 0) {
            $stmt = $db->prepare('SELECT username FROM user WHERE value = :id LIMIT 1');
            $stmt->execute([':id' => $actorId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && isset($row['username'])) {
                $username = (string) $row['username'];
            }
        }
        if (isset($_SESSION['uid'], $_SESSION['role']) && (int) $_SESSION['uid'] === $actorId && is_string($_SESSION['role'])) {
            $role = $_SESSION['role'];
        }
        return ['username' => $username, 'role' => $role];
    }
}

if (!function_exists('rc_retention_log')) {
    function rc_retention_log(
        PDO $db,
        int $cycleId,
        string $action,
        string $description,
        int $actorId,
        string $operationId,
        ?string $previousStatus = null,
        ?string $newStatus = null
    ): void {
        $u = rc_retention_user_info($db, $actorId);
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null;
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null;
        $stmt = $db->prepare("
            INSERT INTO risk_review_cycle_logs
                (review_cycle_id, action, description, user_id, username, role, ip_address, user_agent,
                 operation_id, previous_status, new_status)
            VALUES
                (:cycle_id, :action, :description, :user_id, :username, :role, :ip, :ua,
                 :operation_id, :previous_status, :new_status)
        ");
        $stmt->bindValue(':cycle_id', $cycleId, PDO::PARAM_INT);
        $stmt->bindValue(':action', $action, PDO::PARAM_STR);
        $stmt->bindValue(':description', $description, PDO::PARAM_STR);
        $stmt->bindValue(':user_id', $actorId, PDO::PARAM_INT);
        $stmt->bindValue(':username', $u['username'], PDO::PARAM_STR);
        $stmt->bindValue(':role', $u['role'] === '' ? null : $u['role'], $u['role'] === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':ip', $ip, $ip === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':ua', $ua, $ua === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':operation_id', $operationId, PDO::PARAM_STR);
        $stmt->bindValue(':previous_status', $previousStatus, $previousStatus === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':new_status', $newStatus, $newStatus === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();
    }
}

if (!function_exists('rc_retention_audit_event')) {
    function rc_retention_audit_event(
        PDO $db,
        int $cycleId,
        string $action,
        string $message,
        int $actorId,
        string $operationId
    ): void {
        $stmt = $db->prepare("
            INSERT INTO audit_log (risk_id, user_id, message, log_type, operation_id)
            VALUES (0, :user_id, :message, 'review_cycle', :operation_id)
        ");
        $stmt->bindValue(':user_id', $actorId, PDO::PARAM_INT);
        $stmt->bindValue(':message', '[review_cycle:' . $cycleId . '][' . $action . '] ' . $message, PDO::PARAM_STR);
        $stmt->bindValue(':operation_id', $operationId, PDO::PARAM_STR);
        $stmt->execute();
    }
}

if (!function_exists('rc_retention_row_hash')) {
    function rc_retention_row_hash(array $rows): string
    {
        return hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

if (!function_exists('rc_retention_snapshot_state')) {
    function rc_retention_snapshot_state(PDO $db, int $cycleId, bool $archive): array
    {
        if ($archive) {
            $sql = "
                SELECT original_snapshot_id, original_risk_id, risk_code, prefix_code, risk_name,
                       risk_category, risk_assessment, cia_confidentiality, cia_integrity,
                       cia_availability, inherent_likelihood, inherent_impact, inherent_risk_score,
                       current_likelihood, current_impact, current_risk_score, current_solution,
                       target_likelihood, target_impact, target_risk_score, security_requirements,
                       current_controls_summary, target_strategy, target_controls_summary,
                       snapshot_timestamp, created_at, created_by_user_id
                FROM risk_review_snapshot_archive
                WHERE review_cycle_id = :cid
                ORDER BY original_snapshot_id
            ";
        } else {
            $sql = "
                SELECT id AS original_snapshot_id, risk_id AS original_risk_id, risk_code, prefix_code, risk_name,
                       risk_category, risk_assessment, cia_confidentiality, cia_integrity,
                       cia_availability, inherent_likelihood, inherent_impact, inherent_risk_score,
                       current_likelihood, current_impact, current_risk_score, current_solution,
                       target_likelihood, target_impact, target_risk_score, security_requirements,
                       current_controls_summary, target_strategy, target_controls_summary,
                       snapshot_timestamp, created_at, created_by_user_id
                FROM risk_review_snapshots
                WHERE review_cycle_id = :cid
                ORDER BY id
            ";
        }
        $stmt = $db->prepare($sql);
        $stmt->execute([':cid' => $cycleId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return ['count' => count($rows), 'hash' => rc_retention_row_hash($rows)];
    }
}

if (!function_exists('rc_retention_log_state')) {
    function rc_retention_log_state(PDO $db, int $cycleId, bool $archive): array
    {
        if ($archive) {
            $sql = "
                SELECT original_log_id, action, description, user_id, username, role, ip_address,
                       user_agent, previous_status, new_status, original_operation_id, source_created_at
                FROM risk_review_cycle_log_archive
                WHERE review_cycle_id = :cid
                ORDER BY original_log_id
            ";
        } else {
            $sql = "
                SELECT id AS original_log_id, action, description, user_id, username, role, ip_address,
                       user_agent, previous_status, new_status, operation_id AS original_operation_id,
                       created_at AS source_created_at
                FROM risk_review_cycle_logs
                WHERE review_cycle_id = :cid
                ORDER BY id
            ";
        }
        $stmt = $db->prepare($sql);
        $stmt->execute([':cid' => $cycleId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return ['count' => count($rows), 'hash' => rc_retention_row_hash($rows)];
    }
}

if (!function_exists('rc_retention_approval_state')) {
    function rc_retention_approval_state(PDO $db, int $cycleId, bool $archive): array
    {
        if ($archive) {
            $sql = "
                SELECT original_approval_id, risk_id, approval_level, reviewer_id, status, comment,
                       reviewed_at, source_created_at, created_by
                FROM review_cycle_risk_approval_archive
                WHERE review_cycle_id = :cid
                ORDER BY original_approval_id
            ";
        } else {
            $sql = "
                SELECT id AS original_approval_id, risk_id, approval_level, reviewer_id, status, comment,
                       reviewed_at, created_at AS source_created_at, created_by
                FROM review_cycle_risk_approvals
                WHERE review_cycle_id = :cid
                ORDER BY id
            ";
        }
        $stmt = $db->prepare($sql);
        $stmt->execute([':cid' => $cycleId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return ['count' => count($rows), 'hash' => rc_retention_row_hash($rows)];
    }
}

if (!function_exists('rc_retention_source_state')) {
    function rc_retention_source_state(PDO $db, int $cycleId): array
    {
        return [
            'snapshots' => rc_retention_snapshot_state($db, $cycleId, false),
            'logs' => rc_retention_log_state($db, $cycleId, false),
            'approvals' => rc_retention_approval_state($db, $cycleId, false),
        ];
    }
}

if (!function_exists('rc_retention_operation_upsert')) {
    function rc_retention_operation_upsert(
        PDO $db,
        string $operationId,
        int $cycleId,
        string $action,
        int $actorId,
        string $reason,
        string $sourceStatus
    ): void {
        $stmt = $db->prepare("
            INSERT INTO review_cycle_archive_operation
                (operation_id, cycle_id, action, actor_user_id, reason, source_status, status, started_at)
            VALUES
                (:op, :cycle_id, :action, :actor, :reason, :source_status, 'in_progress', NOW())
            ON DUPLICATE KEY UPDATE
                cycle_id = VALUES(cycle_id), action = VALUES(action), actor_user_id = VALUES(actor_user_id),
                reason = VALUES(reason), source_status = VALUES(source_status), status = 'in_progress',
                error_text = NULL
        ");
        $stmt->bindValue(':op', $operationId, PDO::PARAM_STR);
        $stmt->bindValue(':cycle_id', $cycleId, PDO::PARAM_INT);
        $stmt->bindValue(':action', $action, PDO::PARAM_STR);
        $stmt->bindValue(':actor', $actorId, PDO::PARAM_INT);
        $stmt->bindValue(':reason', $reason, PDO::PARAM_STR);
        $stmt->bindValue(':source_status', $sourceStatus, PDO::PARAM_STR);
        $stmt->execute();
    }
}

if (!function_exists('rc_retention_operation_update')) {
    function rc_retention_operation_update(
        PDO $db,
        string $operationId,
        array $counts,
        string $status,
        ?string $error = null
    ): void {
        $stmt = $db->prepare("
            UPDATE review_cycle_archive_operation
            SET snapshot_count = :snap, log_count = :logs, approval_count = :appr,
                status = :status, error_text = :error,
                completed_at = CASE WHEN :status2 IN ('verified','completed','failed') THEN NOW() ELSE completed_at END
            WHERE operation_id = :op
        ");
        $stmt->bindValue(':snap', (int) ($counts['snapshots'] ?? 0), PDO::PARAM_INT);
        $stmt->bindValue(':logs', (int) ($counts['logs'] ?? 0), PDO::PARAM_INT);
        $stmt->bindValue(':appr', (int) ($counts['approvals'] ?? 0), PDO::PARAM_INT);
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->bindValue(':status2', $status, PDO::PARAM_STR);
        $stmt->bindValue(':error', $error, $error === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':op', $operationId, PDO::PARAM_STR);
        $stmt->execute();
    }
}

if (!function_exists('rc_retention_archive_in_tx')) {
    function rc_retention_archive_in_tx(
        PDO $db,
        int $cycleId,
        string $operationId,
        string $action,
        int $actorId,
        string $reason,
        array $cycleRow
    ): array {
        $source = rc_retention_source_state($db, $cycleId);

        rc_retention_operation_upsert($db, $operationId, $cycleId, $action, $actorId, $reason, (string) $cycleRow['status']);

        // Cycle metadata.
        $stmt = $db->prepare("
            INSERT INTO risk_review_cycle_archive
                (original_cycle_id, cycle_name, year, center_id, center_name, frameworks, status,
                 current_approval_level, created_by_user_id, created_by_username, created_by_role,
                 created_at, approved_by_user_id, approved_by_username, approved_by_role, approved_at,
                 submitted_at, submitted_by, approval_comment, operation_id, archived_at, archived_by)
            SELECT id, cycle_name, year, center_id, center_name, frameworks, status,
                   current_approval_level, created_by_user_id, created_by_username, created_by_role,
                   created_at, approved_by_user_id, approved_by_username, approved_by_role, approved_at,
                   submitted_at, submitted_by, approval_comment, :op, NOW(), :actor
            FROM risk_review_cycles WHERE id = :cid
            ON DUPLICATE KEY UPDATE original_cycle_id = original_cycle_id
        ");
        $stmt->bindValue(':op', $operationId, PDO::PARAM_STR);
        $stmt->bindValue(':actor', $actorId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $cycleId, PDO::PARAM_INT);
        $stmt->execute();

        // Snapshots.
        $stmt = $db->prepare("
            INSERT INTO risk_review_snapshot_archive
                (original_snapshot_id, review_cycle_id, original_risk_id, risk_code, prefix_code,
                 risk_name, risk_category, risk_assessment, cia_confidentiality, cia_integrity,
                 cia_availability, inherent_likelihood, inherent_impact, inherent_risk_score,
                 current_likelihood, current_impact, current_risk_score, current_solution,
                 target_likelihood, target_impact, target_risk_score, security_requirements,
                 current_controls_summary, target_strategy, target_controls_summary,
                 snapshot_timestamp, created_at, created_by_user_id, archived_at, archived_by, operation_id)
            SELECT id, review_cycle_id, risk_id, risk_code, prefix_code,
                   risk_name, risk_category, risk_assessment, cia_confidentiality, cia_integrity,
                   cia_availability, inherent_likelihood, inherent_impact, inherent_risk_score,
                   current_likelihood, current_impact, current_risk_score, current_solution,
                   target_likelihood, target_impact, target_risk_score, security_requirements,
                   current_controls_summary, target_strategy, target_controls_summary,
                   snapshot_timestamp, created_at, created_by_user_id, NOW(), :actor, :op
            FROM risk_review_snapshots WHERE review_cycle_id = :cid
            ON DUPLICATE KEY UPDATE original_snapshot_id = original_snapshot_id
        ");
        $stmt->bindValue(':actor', $actorId, PDO::PARAM_INT);
        $stmt->bindValue(':op', $operationId, PDO::PARAM_STR);
        $stmt->bindValue(':cid', $cycleId, PDO::PARAM_INT);
        $stmt->execute();

        // Logs.
        $stmt = $db->prepare("
            INSERT INTO risk_review_cycle_log_archive
                (original_log_id, review_cycle_id, action, description, user_id, username, role,
                 ip_address, user_agent, previous_status, new_status, original_operation_id,
                 source_created_at, operation_id, archived_at, archived_by)
            SELECT id, review_cycle_id, action, description, user_id, username, role,
                   ip_address, user_agent, previous_status, new_status, operation_id,
                   created_at, :op, NOW(), :actor
            FROM risk_review_cycle_logs WHERE review_cycle_id = :cid
            ON DUPLICATE KEY UPDATE original_log_id = original_log_id
        ");
        $stmt->bindValue(':op', $operationId, PDO::PARAM_STR);
        $stmt->bindValue(':actor', $actorId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $cycleId, PDO::PARAM_INT);
        $stmt->execute();

        // Approvals.
        $stmt = $db->prepare("
            INSERT INTO review_cycle_risk_approval_archive
                (original_approval_id, review_cycle_id, risk_id, approval_level, reviewer_id, status,
                 comment, reviewed_at, source_created_at, created_by, operation_id, archived_at, archived_by)
            SELECT id, review_cycle_id, risk_id, approval_level, reviewer_id, status,
                   comment, reviewed_at, created_at, created_by, :op, NOW(), :actor
            FROM review_cycle_risk_approvals WHERE review_cycle_id = :cid
            ON DUPLICATE KEY UPDATE original_approval_id = original_approval_id
        ");
        $stmt->bindValue(':op', $operationId, PDO::PARAM_STR);
        $stmt->bindValue(':actor', $actorId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $cycleId, PDO::PARAM_INT);
        $stmt->execute();

        // Verify archive completeness/content against the captured source state.
        $archive = [
            'snapshots' => rc_retention_snapshot_state($db, $cycleId, true),
            'logs' => rc_retention_log_state($db, $cycleId, true),
            'approvals' => rc_retention_approval_state($db, $cycleId, true),
        ];
        foreach (['snapshots', 'logs', 'approvals'] as $kind) {
            if ($archive[$kind]['count'] !== $source[$kind]['count'] || $archive[$kind]['hash'] !== $source[$kind]['hash']) {
                throw new RuntimeException('Archive verification failed for ' . $kind . ' on review cycle ' . $cycleId . '; destructive action aborted.');
            }
        }
        $stmt = $db->prepare('SELECT COUNT(*) FROM risk_review_cycle_archive WHERE original_cycle_id = :cid');
        $stmt->execute([':cid' => $cycleId]);
        if ((int) $stmt->fetchColumn() !== 1) {
            throw new RuntimeException('Archive verification failed for cycle metadata on review cycle ' . $cycleId . '; destructive action aborted.');
        }

        rc_retention_operation_update($db, $operationId, [
            'snapshots' => $source['snapshots']['count'],
            'logs' => $source['logs']['count'],
            'approvals' => $source['approvals']['count'],
        ], 'verified');

        return ['source' => $source, 'archive' => $archive];
    }
}

if (!function_exists('rc_retention_lock_cycle')) {
    function rc_retention_lock_cycle(PDO $db, int $cycleId): array
    {
        $stmt = $db->prepare('SELECT * FROM risk_review_cycles WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $cycleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Review cycle not found: ' . $cycleId);
        }
        return $row;
    }
}

if (!function_exists('rc_retention_archive_cycle')) {
    function rc_retention_archive_cycle(
        PDO $db,
        int $cycleId,
        int $actorId,
        string $reason = 'archive',
        ?string $operationId = null,
        bool $manageTransaction = true
    ): array {
        $operationId = $operationId ?: rc_retention_new_operation_id();
        $owns = $manageTransaction && !$db->inTransaction();
        if ($owns) {
            $db->beginTransaction();
        }
        try {
            rc_retention_assert_ready($db);
            $cycle = rc_retention_lock_cycle($db, $cycleId);
            $result = rc_retention_archive_in_tx($db, $cycleId, $operationId, 'archive', $actorId, $reason, $cycle);
            rc_retention_operation_update($db, $operationId, [
                'snapshots' => $result['source']['snapshots']['count'],
                'logs' => $result['source']['logs']['count'],
                'approvals' => $result['source']['approvals']['count'],
            ], 'completed');
            if ($owns) {
                $db->commit();
            }
            return [
                'success' => true,
                'operation_id' => $operationId,
                'snapshots' => $result['source']['snapshots']['count'],
                'logs' => $result['source']['logs']['count'],
                'approvals' => $result['source']['approvals']['count'],
            ];
        } catch (Throwable $e) {
            if ($owns && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('rc_retention_delete_cycle')) {
    function rc_retention_delete_cycle(
        PDO $db,
        int $cycleId,
        int $actorId,
        string $reason = 'review_cycle_delete',
        ?string $expectedStatus = null,
        ?string $operationId = null,
        bool $manageTransaction = true
    ): array {
        $operationId = $operationId ?: rc_retention_new_operation_id();
        $owns = $manageTransaction && !$db->inTransaction();
        if ($owns) {
            $db->beginTransaction();
        }
        try {
            rc_retention_assert_ready($db);
            $cycle = rc_retention_lock_cycle($db, $cycleId);
            if ($expectedStatus !== null && (string) $cycle['status'] !== $expectedStatus) {
                throw new RuntimeException('Review cycle status changed to "' . $cycle['status'] . '"; delete aborted.');
            }
            $result = rc_retention_archive_in_tx($db, $cycleId, $operationId, 'delete', $actorId, $reason, $cycle);

            foreach (['review_cycle_risk_approvals', 'review_cycle_risks', 'review_cycle_to_framework'] as $table) {
                $stmt = $db->prepare("DELETE FROM `{$table}` WHERE review_cycle_id = :cid");
                $stmt->execute([':cid' => $cycleId]);
            }
            $stmt = $db->prepare('DELETE FROM risk_review_cycle_logs WHERE review_cycle_id = :cid');
            $stmt->execute([':cid' => $cycleId]);
            $stmt = $db->prepare('DELETE FROM risk_review_snapshots WHERE review_cycle_id = :cid');
            $stmt->execute([':cid' => $cycleId]);
            $stmt = $db->prepare('DELETE FROM risk_review_cycles WHERE id = :cid');
            $stmt->execute([':cid' => $cycleId]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Review cycle delete affected an unexpected row count; rolled back.');
            }

            rc_retention_audit_event(
                $db,
                $cycleId,
                'review_cycle_deleted',
                'Review cycle archived and deleted (operation ' . $operationId . '); snapshots=' . $result['source']['snapshots']['count']
                    . ', logs=' . $result['source']['logs']['count']
                    . ', approvals=' . $result['source']['approvals']['count'] . '.',
                $actorId,
                $operationId
            );

            rc_retention_operation_update($db, $operationId, [
                'snapshots' => $result['source']['snapshots']['count'],
                'logs' => $result['source']['logs']['count'],
                'approvals' => $result['source']['approvals']['count'],
            ], 'completed');

            if ($owns) {
                $db->commit();
            }
            return [
                'success' => true,
                'operation_id' => $operationId,
                'snapshots' => $result['source']['snapshots']['count'],
                'logs' => $result['source']['logs']['count'],
                'approvals' => $result['source']['approvals']['count'],
            ];
        } catch (Throwable $e) {
            if ($owns && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('rc_retention_revert_to_draft')) {
    function rc_retention_revert_to_draft(
        PDO $db,
        int $cycleId,
        int $actorId,
        string $reason = 'admin_override',
        ?string $operationId = null,
        bool $manageTransaction = true
    ): array {
        $operationId = $operationId ?: rc_retention_new_operation_id();
        $owns = $manageTransaction && !$db->inTransaction();
        if ($owns) {
            $db->beginTransaction();
        }
        try {
            rc_retention_assert_ready($db);
            $cycle = rc_retention_lock_cycle($db, $cycleId);
            $current = (string) $cycle['status'];
            if ($current === 'Draft') {
                if ($owns) {
                    $db->commit();
                }
                return ['success' => true, 'message' => 'Cycle is already Draft; no transition recorded.', 'operation_id' => $operationId];
            }
            if ($current !== 'Approved') {
                throw new RuntimeException('Invalid status transition from "' . $current . '" to "Draft".');
            }

            $beforeSnapshots = rc_retention_snapshot_state($db, $cycleId, false);
            rc_retention_operation_upsert($db, $operationId, $cycleId, 'approved_to_draft', $actorId, $reason, $current);

            $stmt = $db->prepare("
                UPDATE risk_review_cycles
                SET status = 'Draft',
                    submitted_at = NULL, submitted_by = NULL,
                    approved_at = NULL, approved_by_user_id = NULL,
                    approved_by_username = NULL, approved_by_role = NULL,
                    approval_comment = NULL
                WHERE id = :cid AND status = 'Approved'
            ");
            $stmt->execute([':cid' => $cycleId]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Approved -> Draft transition affected an unexpected row count; rolled back.');
            }

            rc_retention_log(
                $db,
                $cycleId,
                'admin_override',
                'Admin override: Approved cycle reverted to Draft (operation ' . $operationId . '). Snapshots preserved.',
                $actorId,
                $operationId,
                'Approved',
                'Draft'
            );

            $afterSnapshots = rc_retention_snapshot_state($db, $cycleId, false);
            if ($afterSnapshots['count'] !== $beforeSnapshots['count'] || $afterSnapshots['hash'] !== $beforeSnapshots['hash']) {
                throw new RuntimeException('Snapshot preservation verification failed during Approved -> Draft; rolled back.');
            }

            rc_retention_operation_update($db, $operationId, [
                'snapshots' => $beforeSnapshots['count'],
                'logs' => 1,
                'approvals' => 0,
            ], 'completed');

            if ($owns) {
                $db->commit();
            }
            return ['success' => true, 'message' => 'Cycle status changed to Draft.', 'operation_id' => $operationId];
        } catch (Throwable $e) {
            if ($owns && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('rc_retention_archive_all_cycles')) {
    function rc_retention_archive_all_cycles(PDO $db, int $actorId, string $reason = 'archive_all'): array
    {
        $owns = !$db->inTransaction();
        if ($owns) {
            $db->beginTransaction();
        }
        try {
            rc_retention_assert_ready($db);
            $stmt = $db->query('SELECT * FROM risk_review_cycles ORDER BY id FOR UPDATE');
            $cycles = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $operations = [];
            foreach ($cycles as $cycle) {
                $op = rc_retention_new_operation_id();
                $result = rc_retention_archive_in_tx($db, (int) $cycle['id'], $op, 'archive', $actorId, $reason, $cycle);
                rc_retention_operation_update($db, $op, [
                    'snapshots' => $result['source']['snapshots']['count'],
                    'logs' => $result['source']['logs']['count'],
                    'approvals' => $result['source']['approvals']['count'],
                ], 'completed');
                $operations[] = $op;
            }
            if ($owns) {
                $db->commit();
            }
            return ['success' => true, 'operations' => $operations, 'cycles' => count($cycles)];
        } catch (Throwable $e) {
            if ($owns && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
