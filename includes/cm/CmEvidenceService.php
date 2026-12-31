<?php
declare(strict_types=1);

namespace Cm;

use PDO;

final class CmEvidenceService
{
    public const MAX_BYTES = 10485760; // 10 MB

    public const ALLOWED_EXTENSIONS = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
    ];

    public static function storageRoot(): string
    {
        $root = dirname(__DIR__, 2) . '/storage/cm_evidence';
        if (!is_dir($root)) {
            @mkdir($root, 0750, true);
        }
        $htaccess = $root . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
        }
        return $root;
    }

    public static function storeRawContent(
        PDO $db,
        string $entityType,
        int $entityId,
        string $originalFileName,
        string $rawBytes,
        int $uploadedBy
    ): array {
        $validTypes = ['MEASURE_ASSESSMENT', 'RISK_CONTROL_ASSESSMENT', 'EXCEPTION'];
        if (!in_array($entityType, $validTypes, true) || $entityId <= 0) {
            throw new CmValidationException('Invalid evidence entity_type or entity_id');
        }

        $size = strlen($rawBytes);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new CmValidationException('Evidence file size must be between 1 byte and 10 MB');
        }

        $safeBase = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($originalFileName));
        $ext = strtolower((string) pathinfo($safeBase, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED_EXTENSIONS[$ext])) {
            throw new CmValidationException('Disallowed file extension: ' . $ext);
        }
        $mime = self::ALLOWED_EXTENSIONS[$ext];

        $sha256 = hash('sha256', $rawBytes);
        $storedName = date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $relPath = $storedName;
        $fullPath = self::storageRoot() . '/' . $relPath;

        if (file_put_contents($fullPath, $rawBytes) === false) {
            throw new CmValidationException('Failed to write evidence file to protected storage');
        }

        $stmt = $db->prepare(
            'INSERT INTO cm_evidence_attachments
                (entity_type, entity_id, file_name, storage_path, mime_type, file_size_bytes, sha256_checksum, validation_state, uploaded_by)
             VALUES
                (:et, :eid, :fn, :sp, :mt, :sz, :sha, "UNVERIFIED", :uid)'
        );
        $stmt->execute([
            ':et' => $entityType,
            ':eid' => $entityId,
            ':fn' => substr($safeBase, 0, 255),
            ':sp' => $relPath,
            ':mt' => $mime,
            ':sz' => $size,
            ':sha' => $sha256,
            ':uid' => $uploadedBy,
        ]);
        $id = (int) $db->lastInsertId();

        CmAuditService::record($db, 'EVIDENCE', $id, 'EVIDENCE_UPLOAD', $uploadedBy, null, [
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'file_name' => $safeBase,
            'sha256_checksum' => $sha256,
            'file_size_bytes' => $size,
        ]);

        return [
            'id' => $id,
            'file_name' => $safeBase,
            'mime_type' => $mime,
            'file_size_bytes' => $size,
            'sha256_checksum' => $sha256,
            'storage_path' => $relPath,
        ];
    }

    public static function getForDownload(PDO $db, int $evidenceId): array
    {
        $stmt = $db->prepare('SELECT * FROM cm_evidence_attachments WHERE id = :id AND is_archived = 0');
        $stmt->execute([':id' => $evidenceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Evidence attachment not found or archived');
        }
        $fullPath = self::storageRoot() . '/' . basename((string) $row['storage_path']);
        if (!is_file($fullPath)) {
            throw new CmValidationException('Evidence file missing on storage');
        }
        $row['full_path'] = $fullPath;
        return $row;
    }

    public static function archive(PDO $db, int $evidenceId, int $actorUserId): void
    {
        $upd = $db->prepare('UPDATE cm_evidence_attachments SET is_archived = 1 WHERE id = :id AND is_archived = 0');
        $upd->execute([':id' => $evidenceId]);
        if ($upd->rowCount() > 0) {
            CmAuditService::record($db, 'EVIDENCE', $evidenceId, 'EVIDENCE_ARCHIVE', $actorUserId, ['is_archived' => 0], ['is_archived' => 1]);
        }
    }
}
