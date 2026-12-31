<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Historical Risk Review snapshot retention (V-04).
 *
 * Migration 139 installs a BEFORE DELETE trigger on `risks` that copies the
 * Risk's review snapshots into `risk_review_snapshot_archive` before the FK
 * cascade removes the originals. The archive table has no FK to risks and uses
 * `original_risk_id`, so archived history does not block future deletions.
 */

if (!function_exists('risk_review_archive_table_exists')) {
    function risk_review_archive_table_exists(PDO $db): bool
    {
        $stmt = $db->prepare("SHOW TABLES LIKE 'risk_review_snapshot_archive'");
        $stmt->execute();
        return (bool) $stmt->fetchColumn();
    }
}

if (!function_exists('risk_review_archive_trigger_exists')) {
    function risk_review_archive_trigger_exists(PDO $db): bool
    {
        $stmt = $db->prepare("
            SELECT COUNT(*)
            FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA = DATABASE()
              AND TRIGGER_NAME = 'trg_risks_archive_review_snapshots'
        ");
        $stmt->execute();
        return (int) $stmt->fetchColumn() > 0;
    }
}

if (!function_exists('risk_review_archive_is_ready')) {
    function risk_review_archive_is_ready(PDO $db): bool
    {
        return risk_review_archive_table_exists($db) && risk_review_archive_trigger_exists($db);
    }
}

if (!function_exists('risk_review_archive_assert_ready')) {
    function risk_review_archive_assert_ready(PDO $db): void
    {
        if (!risk_review_archive_is_ready($db)) {
            throw new RuntimeException(
                'Historical Risk Review snapshot archiving is not available. Run migration 139 before deleting Risks.'
            );
        }
    }
}

if (!function_exists('risk_review_archive_rows_for_risk')) {
    /**
     * @return array<int, array<string, mixed>>
     */
    function risk_review_archive_rows_for_risk(int $riskId): array
    {
        if ($riskId <= 0) {
            return [];
        }
        $db = db_open();
        try {
            if (!risk_review_archive_table_exists($db)) {
                return [];
            }
            $stmt = $db->prepare('
                SELECT *
                FROM risk_review_snapshot_archive
                WHERE original_risk_id = :risk_id
                ORDER BY id ASC
            ');
            $stmt->execute([':risk_id' => $riskId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('risk_review_archive_count_for_risk')) {
    function risk_review_archive_count_for_risk(int $riskId): int
    {
        return count(risk_review_archive_rows_for_risk($riskId));
    }
}
