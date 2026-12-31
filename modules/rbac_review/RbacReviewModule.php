<?php

declare(strict_types=1);

/**
 * RBAC Access Review workflow module.
 */

require_once realpath(__DIR__ . '/../../includes/functions.php');
require_once realpath(__DIR__ . '/../../includes/rbac_continuous_governance.php');

final class RbacReviewModule
{
    /** @param PDO|\CeProfilerPdoProxy $db */
    public function __construct(private $db)
    {
    }

    public function ensureSchema(): void
    {
        if (rbac_governance_table_exists($this->db, 'rbac_access_reviews')) {
            return;
        }
        $path = realpath(__DIR__ . '/../../database/migrations/115_rbac_continuous_governance.sql');
        if ($path && is_file($path)) {
            $this->db->exec((string) file_get_contents($path));
        }
    }

    public function createReviewCycle(string $cycleCode, string $title, int $reviewerId, int $createdBy, ?string $dueDate = null): int
    {
        $this->ensureSchema();
        $stmt = $this->db->prepare(
            'INSERT INTO rbac_access_review_cycles
                (review_cycle, title, reviewer_id, status, due_date, created_by)
             VALUES (:cycle, :title, :reviewer, :status, :due, :by)'
        );
        $stmt->execute([
            ':cycle' => $cycleCode,
            ':title' => $title,
            ':reviewer' => $reviewerId,
            ':status' => 'OPEN',
            ':due' => $dueDate,
            ':by' => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function populateCycleUsers(int $cycleId, string $cycleCode): int
    {
        $rows = $this->db->query(
            'SELECT u.value AS user_id,
                    GROUP_CONCAT(DISTINCT UPPER(r.slug) ORDER BY r.slug) AS roles,
                    GROUP_CONCAT(DISTINCT CONCAT(UPPER(r.slug), ":", rs.scope_type) ORDER BY r.slug) AS scopes
             FROM user u
             INNER JOIN role_scopes rs ON rs.user_id = u.value
             INNER JOIN roles r ON r.id = rs.role_id
             WHERE u.enabled = 1
             GROUP BY u.value'
        )->fetchAll(PDO::FETCH_ASSOC);

        $insert = $this->db->prepare(
            'INSERT INTO rbac_access_reviews
                (review_cycle_id, review_cycle, user_id, current_roles, current_scopes, reviewer_id)
             VALUES (:cid, :cycle, :uid, :roles, :scopes, :reviewer)'
        );

        $cycle = $this->db->prepare('SELECT reviewer_id FROM rbac_access_review_cycles WHERE id = :id');
        $cycle->execute([':id' => $cycleId]);
        $reviewerId = (int) $cycle->fetchColumn();

        $count = 0;
        foreach ($rows as $row) {
            $insert->execute([
                ':cid' => $cycleId,
                ':cycle' => $cycleCode,
                ':uid' => (int) $row['user_id'],
                ':roles' => (string) $row['roles'],
                ':scopes' => (string) $row['scopes'],
                ':reviewer' => $reviewerId,
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * @param string $decision APPROVED|REVOKE_ROLE|CHANGE_SCOPE|REJECT
     */
    public function recordDecision(int $reviewId, int $reviewerId, string $decision, string $comments = ''): bool
    {
        $allowed = ['APPROVED', 'REVOKE_ROLE', 'CHANGE_SCOPE', 'REJECT'];
        if (!in_array($decision, $allowed, true)) {
            return false;
        }

        $stmt = $this->db->prepare(
            'UPDATE rbac_access_reviews
             SET decision = :decision, comments = :comments, reviewer_id = :reviewer, completed_at = NOW()
             WHERE id = :id'
        );

        return $stmt->execute([
            ':decision' => $decision,
            ':comments' => $comments,
            ':reviewer' => $reviewerId,
            ':id' => $reviewId,
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function listPendingReviews(?int $cycleId = null): array
    {
        $this->ensureSchema();
        $sql = 'SELECT ar.*, u.username, u.name
                FROM rbac_access_reviews ar
                INNER JOIN user u ON u.value = ar.user_id
                WHERE (ar.decision IS NULL OR ar.decision = "")';
        if ($cycleId !== null) {
            $sql .= ' AND ar.review_cycle_id = ' . (int) $cycleId;
        }
        $sql .= ' ORDER BY ar.id';

        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string, mixed> */
    public function cycleStats(): array
    {
        $this->ensureSchema();
        $total = (int) $this->db->query('SELECT COUNT(*) FROM rbac_access_reviews')->fetchColumn();
        $done = (int) $this->db->query(
            "SELECT COUNT(*) FROM rbac_access_reviews WHERE decision IS NOT NULL AND decision != ''"
        )->fetchColumn();

        return [
            'total' => $total,
            'completed' => $done,
            'pending' => max(0, $total - $done),
            'completed_percent' => $total > 0 ? (int) round(($done / $total) * 100) : 0,
        ];
    }
}
