<?php

declare(strict_types=1);

require_once realpath(__DIR__ . '/functions.php');
require_once realpath(__DIR__ . '/rbac_continuous_governance.php');

/** @param PDO|\CeProfilerPdoProxy $db */
function rbac_exception_ensure_schema($db): void
{
    if (rbac_governance_table_exists($db, 'rbac_exceptions')) {
        return;
    }
    $path = realpath(__DIR__ . '/../database/migrations/115_rbac_continuous_governance.sql');
    if ($path && is_file($path)) {
        $db->exec((string) file_get_contents($path));
    }
}

/**
 * @param PDO|\CeProfilerPdoProxy $db
 * @return list<array<string, mixed>>
 */
function rbac_exception_list_active($db, ?int $userId = null): array
{
    rbac_exception_ensure_schema($db);
    $sql = "SELECT * FROM rbac_exceptions WHERE status = 'APPROVED' AND expires_at > NOW()";
    if ($userId !== null && $userId > 0) {
        $sql .= ' AND user_id = ' . (int) $userId;
    }
    $sql .= ' ORDER BY expires_at';

    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** @param PDO|\CeProfilerPdoProxy $db */
function rbac_exception_request(
    $db,
    int $userId,
    string $type,
    string $reason,
    int $requestedBy,
    string $expiresAt
): int {
    rbac_exception_ensure_schema($db);
    $stmt = $db->prepare(
        'INSERT INTO rbac_exceptions
            (user_id, exception_type, reason, requested_by, expires_at, status)
         VALUES (:uid, :type, :reason, :by, :exp, :status)'
    );
    $stmt->execute([
        ':uid' => $userId,
        ':type' => $type,
        ':reason' => $reason,
        ':by' => $requestedBy,
        ':exp' => $expiresAt,
        ':status' => 'REQUESTED',
    ]);

    return (int) $db->lastInsertId();
}

/** @param PDO|\CeProfilerPdoProxy $db */
function rbac_exception_decide($db, int $exceptionId, int $approverId, string $status): bool
{
    $allowed = ['APPROVED', 'REJECTED', 'EXPIRED'];
    if (!in_array($status, $allowed, true)) {
        return false;
    }

    rbac_exception_ensure_schema($db);
    $stmt = $db->prepare(
        'UPDATE rbac_exceptions SET status = :status, approved_by = :by, updated_at = NOW() WHERE id = :id'
    );

    return $stmt->execute([':status' => $status, ':by' => $approverId, ':id' => $exceptionId]);
}

/** @param PDO|\CeProfilerPdoProxy $db */
function rbac_exception_expire_due($db): int
{
    rbac_exception_ensure_schema($db);

    return (int) $db->exec(
        "UPDATE rbac_exceptions SET status = 'EXPIRED', updated_at = NOW()
         WHERE status = 'APPROVED' AND expires_at <= NOW()"
    );
}
