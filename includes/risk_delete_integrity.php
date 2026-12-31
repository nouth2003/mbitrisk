<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk deletion dependency, retention, audit-outbox and transactional
 * revalidation layer.
 *
 * Policy:
 *  - Delete live operational relationships inside the core transaction.
 *  - Retain historical/approval/scoring-history/audit records.
 *  - Block deletion when an unclassified operational table still references
 *    the Risk (retention policy not approved).
 *  - Archive historical Risk Review snapshots before the Risk FK cascade
 *    removes them (migration 139).
 */

require_once __DIR__ . '/risk_review_archive.php';

if (!function_exists('risk_delete_dependency_policy')) {
    /**
     * @return array{delete: string[], retain: string[], cascade: string[]}
     */
    function risk_delete_dependency_policy(): array
    {
        return [
            'delete' => [
                // Core Risk children already handled explicitly.
                'closures',
                'comments',
                'files',
                'mgmt_reviews',
                'mitigations',
                'risk_to_team',
                'risk_to_location',
                'risk_to_technology',
                'risk_to_additional_stakeholder',
                'risks_to_assets',
                'risks_to_asset_groups',
                'mitigation_accept_users',
                // Live review-cycle membership / approval state.
                'review_cycle_risks',
                'review_cycle_risk_approvals',
                // Live control relationships.
                'risk_controls',
                'risk_control_effectiveness',
                'ce_risk_controls',
                // Live project/control mappings.
                'project_risks',
                'project_assessment_to_risks',
                'framework_control_test_results_to_risks',
                'control_actions',
                'control_risk_coverage',
                'control_proposal_risk_map',
                // Live external/AI mappings.
                'ai_classification_risk_links',
                'jira_issues',
                // Derived caches/maps.
                'risk_ce_state_cache',
                'risk_implicit_control_map',
                'risk_synthetic_target_map',
            ],
            'retain' => [
                // Audit / approval / history.
                'audit_log',
                'approvals',
                'approval_instances',
                'approval_logs',
                'approval_rule_logs',
                'risk_approvals',
                'risk_approval_history',
                'target_risk_audit_log',
                'risk_versions',
                'risk_reassessments',
                'risk_access_log',
                'risk_request_log',
                'permission_log',
                'risk_li_audit_log',
                'risk_code_audit',
                'risk_scoring_history',
                'residual_risk_scoring_history',
                'current_risk_scoring_history',
                'target_risk_scoring_history',
                'risk_control_snapshot',
                // Historical CE decisions, requests, evidence, and findings.
                'ce_change_requests',
                'ce_control_evidence',
                'ce_decision_log',
                'ce_snapshot',
                'finding_risk_reconciliations',
                'project_findings',
                // CE / AI history and queues.
                'ai_decision_feedback_history',
                'ce_change_log',
                'ce_control_learning',
                'ce_effectiveness_audit_log',
                'ce_event_queue',
                'ce_optimizer_decision_log',
                'ce_profiler_slow_traces',
                'ce_proposals',
                'control_interactions',
                'control_marginal_impact',
                'control_promotion_log',
                'control_usage_history',
                // Backups.
                'backup_risk_to_team',
                'backup_risk_controls',
                'backup_risks',
            ],
            'cascade' => [
                'risk_team_relations',
                'risk_review_snapshots',
            ],
        ];
    }
}

if (!function_exists('risk_delete_all_risk_id_base_tables')) {
    /**
     * @return string[]
     */
    function risk_delete_all_risk_id_base_tables(?PDO $db = null): array
    {
        $owns = $db === null;
        if ($owns) {
            $db = db_open();
        }
        try {
            $stmt = $db->query("
                SELECT t.TABLE_NAME
                FROM information_schema.TABLES t
                INNER JOIN information_schema.COLUMNS c
                    ON c.TABLE_SCHEMA = t.TABLE_SCHEMA
                   AND c.TABLE_NAME = t.TABLE_NAME
                   AND c.COLUMN_NAME = 'risk_id'
                WHERE t.TABLE_SCHEMA = DATABASE()
                  AND t.TABLE_TYPE = 'BASE TABLE'
                ORDER BY t.TABLE_NAME
            ");
            return array_values($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } finally {
            if ($owns) {
                db_close($db);
            }
        }
    }
}

if (!function_exists('risk_delete_table_has_rows_for_risks')) {
    /**
     * @param int[] $riskIds
     */
    function risk_delete_table_has_rows_for_risks(PDO $db, string $table, array $riskIds): int
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || empty($riskIds)) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($riskIds), '?'));
        $stmt = $db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE risk_id IN ({$placeholders})");
        $stmt->execute($riskIds);
        return (int) $stmt->fetchColumn();
    }
}

if (!function_exists('risk_delete_validate_dependencies')) {
    /**
     * Block if an unclassified base table still references the Risk.
     *
     * @param int[] $riskIds
     * @return array{valid:bool,blocking_tables:array<string,int>,delete_tables:string[],retain_tables:string[]}
     */
    function risk_delete_validate_dependencies(array $riskIds, ?PDO $db = null): array
    {
        $riskIds = array_values(array_unique(array_filter(array_map('intval', $riskIds))));
        $owns = $db === null;
        if ($owns) {
            $db = db_open();
        }

        $policy = risk_delete_dependency_policy();
        $known = array_fill_keys(
            array_merge($policy['delete'], $policy['retain'], $policy['cascade']),
            true
        );
        $blocking = [];

        try {
            foreach (risk_delete_all_risk_id_base_tables($db) as $table) {
                if (isset($known[$table])) {
                    continue;
                }
                $count = risk_delete_table_has_rows_for_risks($db, $table, $riskIds);
                if ($count > 0) {
                    $blocking[$table] = $count;
                }
            }
        } finally {
            if ($owns) {
                db_close($db);
            }
        }

        return [
            'valid' => empty($blocking),
            'blocking_tables' => $blocking,
            'delete_tables' => $policy['delete'],
            'retain_tables' => $policy['retain'],
        ];
    }
}

if (!function_exists('risk_delete_operational_relationships')) {
    /**
     * Delete live operational relationships inside the caller's transaction.
     *
     * @param int[] $riskIds
     */
    function risk_delete_operational_relationships(PDO $db, array $riskIds): void
    {
        $riskIds = array_values(array_unique(array_filter(array_map('intval', $riskIds))));
        if (empty($riskIds)) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($riskIds), '?'));

        $policy = risk_delete_dependency_policy();
        foreach ($policy['delete'] as $table) {
            if (!table_exists($table)) {
                continue;
            }
            // These tables do not use risk_id as their only key; handled below.
            if (in_array($table, ['files', 'comments', 'closures', 'mgmt_reviews', 'mitigations',
                'risk_scoring_history', 'residual_risk_scoring_history'], true)) {
                continue;
            }
            $stmt = $db->prepare("DELETE FROM `{$table}` WHERE risk_id IN ({$placeholders})");
            $stmt->execute($riskIds);
        }

        // Mitigation junctions are keyed by mitigation_id.
        if (table_exists('mitigation_to_controls')) {
            $stmt = $db->prepare("
                DELETE mtc FROM mitigation_to_controls mtc
                INNER JOIN mitigations m ON m.id = mtc.mitigation_id
                WHERE m.risk_id IN ({$placeholders})
            ");
            $stmt->execute($riskIds);
        }
        if (table_exists('mitigation_to_team')) {
            $stmt = $db->prepare("
                DELETE mtt FROM mitigation_to_team mtt
                INNER JOIN mitigations m ON m.id = mtt.mitigation_id
                WHERE m.risk_id IN ({$placeholders})
            ");
            $stmt->execute($riskIds);
        }

        // Risk tags use a polymorphic taggee table.
        if (table_exists('tags_taggees')) {
            $stmt = $db->prepare("
                DELETE FROM tags_taggees
                WHERE type = 'risk' AND taggee_id IN ({$placeholders})
            ");
            $stmt->execute($riskIds);
        }
    }
}

if (!function_exists('risk_delete_lock_authorized_ids')) {
    /**
     * Reapply organizational/RBAC filters and lock candidate rows inside the
     * caller's transaction.
     *
     * @param int[] $riskIds
     * @return int[]
     */
    function risk_delete_lock_authorized_ids(PDO $db, array $riskIds, array $filters = []): array
    {
        $riskIds = array_values(array_unique(array_filter(array_map('intval', $riskIds))));
        if (empty($riskIds)) {
            return [];
        }

        $bindParams = [];
        $where = build_delete_risk_filter_where($filters, $bindParams, true);

        $idPlaceholders = [];
        foreach ($riskIds as $index => $riskId) {
            $ph = ':lock_risk_id_' . $index;
            $idPlaceholders[] = $ph;
            $bindParams[$ph] = $riskId;
        }

        $sql = "SELECT r.id FROM risks r {$where} AND r.id IN (" . implode(',', $idPlaceholders) . ") ORDER BY r.id ASC FOR UPDATE";
        $stmt = $db->prepare($sql);
        foreach ($bindParams as $key => $value) {
            $stmt->bindValue($key, (int) $value, PDO::PARAM_INT);
        }
        $stmt->execute();

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }
}

if (!function_exists('risk_delete_lock_user_scope')) {
    /**
     * Serialize RBAC scope changes for the deleting actor and clear the
     * process-local RBAC caches so the subsequent filter is built from the
     * locked role_scopes rows.
     */
    function risk_delete_lock_user_scope(PDO $db, int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        $stmt = $db->prepare('SELECT id FROM role_scopes WHERE user_id = :uid ORDER BY id ASC FOR UPDATE');
        $stmt->execute([':uid' => $userId]);
        $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach (['__rbac_unified_scope_cache', '__rbac_unified_perm_cache'] as $cacheKey) {
            if (isset($GLOBALS[$cacheKey]) && is_array($GLOBALS[$cacheKey])) {
                unset($GLOBALS[$cacheKey][$userId]);
            }
        }
    }
}

if (!function_exists('risk_delete_revalidate_rbac_scope')) {
    /**
     * Revalidate every locked Risk against the actor's current RBAC scope.
     *
     * @param int[] $riskIds
     * @return array{valid:bool,out_of_scope:int[]}
     */
    function risk_delete_revalidate_rbac_scope(PDO $db, int $userId, array $riskIds): array
    {
        $riskIds = array_values(array_unique(array_filter(array_map('intval', $riskIds))));
        if ($userId <= 0) {
            return ['valid' => false, 'out_of_scope' => $riskIds];
        }
        if (empty($riskIds)) {
            return ['valid' => true, 'out_of_scope' => []];
        }

        if (!function_exists('get_risk_scope_query_fragment')) {
            require_once __DIR__ . '/permissions.php';
        }
        $scope = get_risk_scope_query_fragment($userId, 'r', false);
        $condition = (string) ($scope['condition'] ?? '0=1');
        if ($condition === '1=1') {
            return ['valid' => true, 'out_of_scope' => []];
        }
        if ($condition === '0=1') {
            return ['valid' => false, 'out_of_scope' => $riskIds];
        }

        $placeholders = [];
        $params = [];
        foreach ($riskIds as $index => $riskId) {
            $ph = ':reval_risk_' . $index;
            $placeholders[] = $ph;
            $params[$ph] = $riskId;
        }

        $sql = "SELECT r.id FROM risks r WHERE r.id IN (" . implode(',', $placeholders) . ") AND ({$condition})";
        $stmt = $db->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, (int) $value, PDO::PARAM_INT);
        }
        $stmt->execute();
        $allowed = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
        $outOfScope = array_values(array_diff($riskIds, $allowed));

        return ['valid' => empty($outOfScope), 'out_of_scope' => $outOfScope];
    }
}

if (!function_exists('risk_delete_job_create')) {
    /**
     * @param int[] $riskIds
     * @return array{id:int,operation_id:string}
     */
    function risk_delete_job_create(PDO $db, array $riskIds, int $actorUserId, string $operationId): array
    {
        $riskIds = array_values(array_unique(array_filter(array_map('intval', $riskIds))));
        $stmt = $db->prepare("
            INSERT INTO risk_deletion_jobs
                (operation_id, risk_ids, actor_user_id, status, audit_status, cleanup_status)
            VALUES
                (:operation_id, :risk_ids, :actor_user_id, 'PENDING', 'PENDING', 'PENDING')
        ");
        $stmt->execute([
            ':operation_id' => $operationId,
            ':risk_ids' => json_encode($riskIds, JSON_UNESCAPED_UNICODE),
            ':actor_user_id' => $actorUserId,
        ]);

        return ['id' => (int) $db->lastInsertId(), 'operation_id' => $operationId];
    }
}

if (!function_exists('risk_delete_job_update')) {
    function risk_delete_job_update(int $jobId, string $status, string $auditStatus, string $cleanupStatus, string $error = ''): void
    {
        if ($jobId <= 0) {
            return;
        }
        $db = db_open();
        try {
            $completed = in_array($status, ['COMPLETED', 'DELETED', 'DELETED_AUDIT_PENDING', 'DELETED_CLEANUP_PENDING', 'FAILED_ROLLED_BACK', 'REJECTED_SCOPE', 'BLOCKED_DEPENDENCIES'], true);
            $stmt = $db->prepare("
                UPDATE risk_deletion_jobs
                SET status = :status,
                    audit_status = :audit_status,
                    cleanup_status = :cleanup_status,
                    last_error = :last_error,
                    claimed_at = NULL,
                    claimed_by = NULL,
                    completed_at = " . ($completed ? 'NOW()' : 'completed_at') . "
                WHERE id = :id
            ");
            $stmt->execute([
                ':status' => $status,
                ':audit_status' => $auditStatus,
                ':cleanup_status' => $cleanupStatus,
                ':last_error' => $error !== '' ? $error : null,
                ':id' => $jobId,
            ]);
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('risk_delete_job_claim_ttl_minutes')) {
    /**
     * A PROCESSING claim older than this may be reclaimed after a crash.
     */
    function risk_delete_job_claim_ttl_minutes(): int
    {
        return 30;
    }
}

if (!function_exists('risk_delete_job_claim')) {
    /**
     * Atomically claim a retryable deletion job for audit/cleanup.
     *
     * Only one caller can hold the claim. A crashed PROCESSING claim becomes
     * reclaimable after the TTL.
     *
     * @return array{claimed:bool,status:string}
     */
    function risk_delete_job_claim(int $jobId, string $token): array
    {
        if ($jobId <= 0 || $token === '') {
            return ['claimed' => false, 'status' => 'INVALID'];
        }

        $ttl = max(1, risk_delete_job_claim_ttl_minutes());
        $db = db_open();
        try {
            $stmt = $db->prepare("
                UPDATE risk_deletion_jobs
                SET status = 'PROCESSING',
                    claimed_at = NOW(),
                    claimed_by = :token,
                    attempts = attempts + 1
                WHERE id = :id
                  AND (
                        status IN ('PENDING', 'DELETED', 'DELETED_AUDIT_PENDING', 'DELETED_CLEANUP_PENDING')
                        OR (
                            status = 'PROCESSING'
                            AND (claimed_at IS NULL OR claimed_at < (NOW() - INTERVAL {$ttl} MINUTE))
                        )
                  )
            ");
            $stmt->execute([':token' => $token, ':id' => $jobId]);
            if ($stmt->rowCount() === 1) {
                return ['claimed' => true, 'status' => 'PROCESSING'];
            }

            $stmt = $db->prepare('SELECT status FROM risk_deletion_jobs WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $jobId]);
            $status = (string) ($stmt->fetchColumn() ?: '');
            return ['claimed' => false, 'status' => $status !== '' ? $status : 'NOT_FOUND'];
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('risk_delete_job_finalize_claim')) {
    /**
     * Finalize a job only if this caller still owns the claim.
     */
    function risk_delete_job_finalize_claim(
        int $jobId,
        string $token,
        string $status,
        string $auditStatus,
        string $cleanupStatus,
        string $error = ''
    ): bool {
        if ($jobId <= 0 || $token === '') {
            return false;
        }

        $completed = in_array($status, ['COMPLETED', 'DELETED', 'DELETED_AUDIT_PENDING', 'DELETED_CLEANUP_PENDING', 'FAILED_ROLLED_BACK', 'REJECTED_SCOPE', 'BLOCKED_DEPENDENCIES'], true);
        $db = db_open();
        try {
            $stmt = $db->prepare("
                UPDATE risk_deletion_jobs
                SET status = :status,
                    audit_status = :audit_status,
                    cleanup_status = :cleanup_status,
                    last_error = :last_error,
                    claimed_at = NULL,
                    claimed_by = NULL,
                    completed_at = " . ($completed ? 'NOW()' : 'completed_at') . "
                WHERE id = :id
                  AND status = 'PROCESSING'
                  AND claimed_by = :token
            ");
            $stmt->execute([
                ':status' => $status,
                ':audit_status' => $auditStatus,
                ':cleanup_status' => $cleanupStatus,
                ':last_error' => $error !== '' ? $error : null,
                ':id' => $jobId,
                ':token' => $token,
            ]);
            return $stmt->rowCount() === 1;
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('risk_delete_job_release_claim')) {
    /**
     * Release a claim after an unexpected failure so a retry can run.
     * Audit and cleanup are idempotent, so a retry is safe.
     */
    function risk_delete_job_release_claim(int $jobId, string $token, string $error): void
    {
        if ($jobId <= 0 || $token === '') {
            return;
        }

        try {
            $db = db_open();
            try {
                $stmt = $db->prepare("
                    UPDATE risk_deletion_jobs
                    SET status = 'DELETED_AUDIT_PENDING',
                        audit_status = 'FAILED',
                        cleanup_status = 'PENDING',
                        last_error = :last_error,
                        claimed_at = NULL,
                        claimed_by = NULL
                    WHERE id = :id
                      AND status = 'PROCESSING'
                      AND claimed_by = :token
                ");
                $stmt->execute([':last_error' => $error, ':id' => $jobId, ':token' => $token]);
            } finally {
                db_close($db);
            }
        } catch (Throwable $e) {
            error_log('[risk_delete_job_release_claim] ' . $e->getMessage());
        }
    }
}

if (!function_exists('risk_delete_audit_event')) {
    /**
     * Idempotent Audit Trail insert keyed by operation_id + risk_id.
     */
    function risk_delete_audit_event(int $riskId, int $actorUserId, string $operationId, string $message): bool
    {
        if ($riskId <= 0 || $operationId === '') {
            return false;
        }

        $db = db_open();
        try {
            // The unique key uk_audit_operation_risk (operation_id, risk_id)
            // makes this atomic. The no-op update keeps retries idempotent
            // without rewriting the original audit message/timestamp.
            $stmt = $db->prepare("
                INSERT INTO audit_log
                    (timestamp, risk_id, user_id, message, log_type, operation_id)
                VALUES
                    (:timestamp, :risk_id, :user_id, :message, 'risk', :operation_id)
                ON DUPLICATE KEY UPDATE operation_id = operation_id
            ");
            $stmt->execute([
                ':timestamp' => date('Y-m-d H:i:s'),
                ':risk_id' => $riskId,
                ':user_id' => $actorUserId,
                ':message' => try_encrypt($message),
                ':operation_id' => $operationId,
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('[risk_delete_audit_event] ' . $e->getMessage());
            return false;
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('risk_delete_job_process')) {
    /**
     * Process post-commit audit and junction cleanup, persist status.
     *
     * @param int[] $riskIds
     * @return array{status:string,job_id:int,operation_id:string,errors:string[]}
     */
    function risk_delete_job_process(int $jobId, array $riskIds, int $actorUserId, string $operationId, string $actorName = ''): array
    {
        $riskIds = array_values(array_unique(array_filter(array_map('intval', $riskIds))));
        $token = bin2hex(random_bytes(16));
        $claim = risk_delete_job_claim($jobId, $token);

        if (!$claim['claimed']) {
            $status = (string) $claim['status'];
            if ($status === 'COMPLETED') {
                return ['status' => 'COMPLETED', 'job_id' => $jobId, 'operation_id' => $operationId, 'errors' => []];
            }
            if ($status === 'PROCESSING') {
                return ['status' => 'IN_PROGRESS', 'job_id' => $jobId, 'operation_id' => $operationId, 'errors' => ['Deletion job is already being processed. Retry after the claim timeout if it is stale.']];
            }
            if ($status === 'NOT_FOUND') {
                return ['status' => 'NOT_FOUND', 'job_id' => $jobId, 'operation_id' => $operationId, 'errors' => ['Deletion job not found.']];
            }
            return ['status' => $status, 'job_id' => $jobId, 'operation_id' => $operationId, 'errors' => ['Deletion job is terminal; no audit/cleanup required.']];
        }

        $errors = [];
        $auditOk = true;
        $cleanupOk = true;

        try {
            $db = db_open();
            try {
                $stmt = $db->prepare('SELECT operation_id, risk_ids, actor_user_id FROM risk_deletion_jobs WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $jobId]);
                $job = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            } finally {
                db_close($db);
            }

            $jobOperationId = (string) ($job['operation_id'] ?? '');
            if ($operationId === '') {
                $operationId = $jobOperationId;
            } elseif ($jobOperationId !== '' && $jobOperationId !== $operationId) {
                risk_delete_job_release_claim($jobId, $token, 'Operation ID mismatch.');
                return [
                    'status' => 'MISMATCH',
                    'job_id' => $jobId,
                    'operation_id' => $operationId,
                    'errors' => ['Deletion job operation ID does not match the requested operation.'],
                ];
            }

            if ($actorUserId <= 0) {
                $actorUserId = (int) ($job['actor_user_id'] ?? 0);
            }

            if (empty($riskIds)) {
                $decoded = json_decode((string) ($job['risk_ids'] ?? ''), true);
                if (is_array($decoded)) {
                    $riskIds = array_values(array_unique(array_filter(array_map('intval', $decoded))));
                }
            }

            foreach ($riskIds as $riskId) {
                $message = "Risk ID \"" . (int) $riskId . "\" was DELETED by username \"" . $actorName . "\".";
                if (!risk_delete_audit_event((int) $riskId, $actorUserId, $operationId, $message)) {
                    $auditOk = false;
                    $errors[] = 'Audit Trail write failed for Risk ' . (int) $riskId;
                }
            }

            try {
                cleanup_after_delete('risks');
                cleanup_after_delete('mitigations');
            } catch (Throwable $e) {
                $cleanupOk = false;
                $errors[] = 'Junction cleanup failed: ' . $e->getMessage();
            }

            if (customization_extra()) {
                try {
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                    foreach ($riskIds as $riskId) {
                        delete_custom_data_by_row_id((int) $riskId, 'risk');
                    }
                } catch (Throwable $e) {
                    $cleanupOk = false;
                    $errors[] = 'Customization cleanup failed: ' . $e->getMessage();
                }
            }
        } catch (Throwable $e) {
            risk_delete_job_release_claim($jobId, $token, $e->getMessage());
            throw $e;
        }

        if ($auditOk && $cleanupOk) {
            $status = 'COMPLETED';
        } elseif (!$auditOk) {
            $status = 'DELETED_AUDIT_PENDING';
        } else {
            $status = 'DELETED_CLEANUP_PENDING';
        }

        $finalized = risk_delete_job_finalize_claim(
            $jobId,
            $token,
            $status,
            $auditOk ? 'DONE' : 'FAILED',
            $cleanupOk ? 'DONE' : 'FAILED',
            implode(' | ', $errors)
        );

        if (!$finalized) {
            $db = db_open();
            try {
                $stmt = $db->prepare('SELECT status FROM risk_deletion_jobs WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $jobId]);
                $currentStatus = (string) ($stmt->fetchColumn() ?: '');
            } finally {
                db_close($db);
            }
            if ($currentStatus === 'COMPLETED') {
                return [
                    'status' => 'COMPLETED',
                    'job_id' => $jobId,
                    'operation_id' => $operationId,
                    'errors' => [],
                ];
            }
            $errors[] = 'Deletion job claim was lost before finalization.';
            return [
                'status' => 'IN_PROGRESS',
                'job_id' => $jobId,
                'operation_id' => $operationId,
                'errors' => $errors,
            ];
        }

        return [
            'status' => $status,
            'job_id' => $jobId,
            'operation_id' => $operationId,
            'errors' => $errors,
        ];
    }
}

if (!function_exists('risk_delete_job_retry')) {
    /**
     * Retry audit/cleanup for a committed deletion job.
     *
     * @return array{status:string,job_id:int,operation_id:string,errors:string[]}
     */
    function risk_delete_job_retry(int $jobId): array
    {
        $db = db_open();
        try {
            $stmt = $db->prepare('SELECT * FROM risk_deletion_jobs WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $jobId]);
            $job = $stmt->fetch(PDO::FETCH_ASSOC);
        } finally {
            db_close($db);
        }

        if (!$job) {
            return ['status' => 'NOT_FOUND', 'job_id' => $jobId, 'operation_id' => '', 'errors' => ['Deletion job not found.']];
        }
        if ($job['status'] === 'COMPLETED') {
            return ['status' => 'COMPLETED', 'job_id' => $jobId, 'operation_id' => (string) $job['operation_id'], 'errors' => []];
        }
        if (in_array((string) $job['status'], ['FAILED_ROLLED_BACK', 'REJECTED_SCOPE', 'BLOCKED_DEPENDENCIES'], true)) {
            return [
                'status' => (string) $job['status'],
                'job_id' => $jobId,
                'operation_id' => (string) $job['operation_id'],
                'errors' => ['Deletion job is terminal; no audit/cleanup is required.'],
            ];
        }

        $riskIds = json_decode((string) $job['risk_ids'], true);
        if (!is_array($riskIds)) {
            $riskIds = [];
        }

        return risk_delete_job_process(
            $jobId,
            array_values(array_map('intval', $riskIds)),
            (int) $job['actor_user_id'],
            (string) $job['operation_id'],
            ''
        );
    }
}

if (!function_exists('risk_delete_job_list_pending')) {
    /**
     * @return array<int, array<string, mixed>>
     */
    function risk_delete_job_list_pending(int $limit = 100): array
    {
        $db = db_open();
        try {
            $limit = max(1, min(1000, $limit));
            $stmt = $db->query("
                SELECT id, operation_id, risk_ids, actor_user_id, status, audit_status,
                       cleanup_status, attempts, last_error, claimed_at, claimed_by,
                       created_at, completed_at
                FROM risk_deletion_jobs
                WHERE status NOT IN ('COMPLETED','FAILED_ROLLED_BACK','REJECTED_SCOPE','BLOCKED_DEPENDENCIES')
                ORDER BY id ASC
                LIMIT {$limit}
            ");
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('delete_risks_transactional_result')) {
    /**
     * Transactional deletion with in-transaction revalidation, dependency
     * blocking and durable post-commit audit/cleanup status.
     *
     * @param int[] $risks
     * @return array{status:string,job_id:int,operation_id:string,errors:string[],blocking_tables:array<string,int>}
     */
    function delete_risks_transactional_result($risks, array $filters = [], ?int $actorUserId = null): array
    {
        $riskIds = array_values(array_unique(array_filter(array_map('intval', (array) $risks))));
        if (empty($riskIds)) {
            return ['status' => 'FAILED_ROLLED_BACK', 'job_id' => 0, 'operation_id' => '', 'errors' => ['No Risk IDs supplied.'], 'blocking_tables' => []];
        }

        $actorUserId = $actorUserId ?? (int) ($_SESSION['uid'] ?? 0);
        $actorName = (string) ($_SESSION['user'] ?? '');
        $operationId = bin2hex(random_bytes(16));
        $db = db_open();
        $jobId = 0;

        try {
            $db->beginTransaction();

            if ($actorUserId <= 0) {
                $db->rollBack();
                return [
                    'status' => 'REJECTED_SCOPE',
                    'job_id' => 0,
                    'operation_id' => $operationId,
                    'errors' => ['No authenticated actor is available for the deletion. No Risks were deleted.'],
                    'blocking_tables' => [],
                ];
            }

            // Serialize role-scope changes for the actor, then build the
            // organizational/RBAC filter from the locked scope.
            risk_delete_lock_user_scope($db, $actorUserId);

            $lockedIds = risk_delete_lock_authorized_ids($db, $riskIds, $filters);
            if (count($lockedIds) !== count($riskIds)) {
                $db->rollBack();
                return [
                    'status' => 'REJECTED_SCOPE',
                    'job_id' => 0,
                    'operation_id' => $operationId,
                    'errors' => ['One or more selected Risks are outside the active filter or authorized scope. No Risks were deleted.'],
                    'blocking_tables' => [],
                ];
            }

            $scopeRevalidation = risk_delete_revalidate_rbac_scope($db, $actorUserId, $lockedIds);
            if (!$scopeRevalidation['valid']) {
                $db->rollBack();
                return [
                    'status' => 'REJECTED_SCOPE',
                    'job_id' => 0,
                    'operation_id' => $operationId,
                    'errors' => ['One or more selected Risks are no longer in the actor\'s RBAC scope (IDs: '
                        . implode(', ', $scopeRevalidation['out_of_scope'])
                        . '). No Risks were deleted.'],
                    'blocking_tables' => [],
                ];
            }

            $dependency = risk_delete_validate_dependencies($riskIds, $db);
            if (!$dependency['valid']) {
                $db->rollBack();
                return [
                    'status' => 'BLOCKED_DEPENDENCIES',
                    'job_id' => 0,
                    'operation_id' => $operationId,
                    'errors' => ['Deletion blocked: unclassified operational relationships must be reviewed first: ' . implode(', ', array_keys($dependency['blocking_tables']))],
                    'blocking_tables' => $dependency['blocking_tables'],
                ];
            }

            $job = risk_delete_job_create($db, $riskIds, $actorUserId, $operationId);
            $jobId = (int) $job['id'];

            risk_delete_operational_relationships($db, $riskIds);

            // Fail closed if the historical snapshot archive is not ready.
            // The trigger installed by migration 139 copies snapshots before
            // the risks FK cascade removes them.
            risk_review_archive_assert_ready($db);

            foreach ($riskIds as $riskId) {
                if (!delete_risk_core($db, $riskId)) {
                    throw new RuntimeException('Failed to delete Risk ID ' . $riskId);
                }
            }

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            db_close($db);
            if ($jobId > 0) {
                risk_delete_job_update($jobId, 'FAILED_ROLLED_BACK', 'PENDING', 'PENDING', $e->getMessage());
            }
            error_log('[delete_risks_transactional_result] ' . $e->getMessage());
            return [
                'status' => 'FAILED_ROLLED_BACK',
                'job_id' => $jobId,
                'operation_id' => $operationId,
                'errors' => [$e->getMessage()],
                'blocking_tables' => [],
            ];
        }

        db_close($db);

        return risk_delete_job_process($jobId, $riskIds, $actorUserId, $operationId, $actorName);
    }
}
