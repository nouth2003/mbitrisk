<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk deletion job health for monitoring/alerting (P2).
 *
 * Read-only. Reports pending/processing recovery jobs, stale claims, old
 * pending jobs, and high-attempt jobs. It never changes job state.
 */

if (!function_exists('risk_delete_job_health')) {
    /**
     * @return array<string, mixed>
     */
    function risk_delete_job_health(?PDO $db = null): array
    {
        $owns = $db === null;
        if ($owns) {
            $db = db_open();
        }

        try {
            $tableExists = (bool) $db->query("SHOW TABLES LIKE 'risk_deletion_jobs'")->fetchColumn();
            if (!$tableExists) {
                return [
                    'table_exists' => false,
                    'healthy' => false,
                    'severity' => 'unknown',
                    'message' => 'risk_deletion_jobs is not available. Run migration 136.',
                    'status_counts' => [],
                    'pending_total' => 0,
                    'stale_processing' => 0,
                    'old_pending' => 0,
                    'high_attempts' => 0,
                ];
            }

            $statusCounts = [];
            foreach ($db->query('SELECT status, COUNT(*) AS c FROM risk_deletion_jobs GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $statusCounts[(string) $row['status']] = (int) $row['c'];
            }

            $pendingStatuses = ['PENDING', 'PROCESSING', 'DELETED_AUDIT_PENDING', 'DELETED_CLEANUP_PENDING'];
            $pendingTotal = 0;
            foreach ($pendingStatuses as $status) {
                $pendingTotal += (int) ($statusCounts[$status] ?? 0);
            }

            $staleProcessing = (int) $db->query("
                SELECT COUNT(*) FROM risk_deletion_jobs
                WHERE status = 'PROCESSING'
                  AND (claimed_at IS NULL OR claimed_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE))
            ")->fetchColumn();

            $oldPending = (int) $db->query("
                SELECT COUNT(*) FROM risk_deletion_jobs
                WHERE status IN ('PENDING', 'DELETED_AUDIT_PENDING', 'DELETED_CLEANUP_PENDING')
                  AND created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ")->fetchColumn();

            $highAttempts = (int) $db->query("
                SELECT COUNT(*) FROM risk_deletion_jobs
                WHERE status NOT IN ('COMPLETED', 'FAILED_ROLLED_BACK', 'REJECTED_SCOPE', 'BLOCKED_DEPENDENCIES')
                  AND attempts >= 3
            ")->fetchColumn();

            $lastCreated = $db->query('SELECT MAX(created_at) FROM risk_deletion_jobs')->fetchColumn();
            $lastCompleted = $db->query('SELECT MAX(completed_at) FROM risk_deletion_jobs')->fetchColumn();
            $lastPending = $db->query("
                SELECT MAX(updated_at) FROM risk_deletion_jobs
                WHERE status IN ('PENDING', 'PROCESSING', 'DELETED_AUDIT_PENDING', 'DELETED_CLEANUP_PENDING')
            ")->fetchColumn();

            $severity = 'ok';
            if ($staleProcessing > 0 || $highAttempts > 0) {
                $severity = 'critical';
            } elseif ($pendingTotal > 0 || $oldPending > 0) {
                $severity = 'warning';
            }

            return [
                'table_exists' => true,
                'healthy' => $severity === 'ok',
                'severity' => $severity,
                'status_counts' => $statusCounts,
                'pending_total' => $pendingTotal,
                'stale_processing' => $staleProcessing,
                'old_pending' => $oldPending,
                'high_attempts' => $highAttempts,
                'last_created_at' => $lastCreated !== false ? $lastCreated : null,
                'last_completed_at' => $lastCompleted !== false ? $lastCompleted : null,
                'last_pending_at' => $lastPending !== false ? $lastPending : null,
            ];
        } finally {
            if ($owns) {
                db_close($db);
            }
        }
    }
}
