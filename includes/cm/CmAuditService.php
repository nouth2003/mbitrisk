<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use RuntimeException;

class CmConflictException extends RuntimeException {}
class CmAuthorizationException extends RuntimeException {}
class CmValidationException extends RuntimeException {}

final class CmAuditService
{
    public static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function record(
        PDO $db,
        string $objectType,
        int $objectId,
        string $action,
        int $actorUserId,
        ?array $before = null,
        ?array $after = null,
        ?string $operationId = null,
        ?string $scopeType = null,
        ?int $scopeId = null
    ): string {
        $opId = $operationId ?: self::uuidV4();
        $stmt = $db->prepare(
            'INSERT INTO cm_audit_log
                (operation_id, object_type, object_id, action, actor_user_id, scope_type, scope_id, before_json, after_json, ip_address, user_agent)
             VALUES
                (:op, :otype, :oid, :act, :uid, :stype, :sid, :before_json, :after_json, :ip, :ua)'
        );
        $stmt->execute([
            ':op' => $opId,
            ':otype' => $objectType,
            ':oid' => $objectId,
            ':act' => $action,
            ':uid' => $actorUserId,
            ':stype' => $scopeType,
            ':sid' => $scopeId,
            ':before_json' => $before !== null ? json_encode($before, JSON_UNESCAPED_UNICODE) : null,
            ':after_json' => $after !== null ? json_encode($after, JSON_UNESCAPED_UNICODE) : null,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ':ua' => isset($_SERVER['HTTP_USER_AGENT']) ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
        ]);
        return $opId;
    }
}
