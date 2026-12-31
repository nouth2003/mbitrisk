<?php
declare(strict_types=1);

namespace Cm;

/**
 * Immutable Key Metadata & Versioned `artifact_key_id` Contract (Gate G4).
 *
 * Canonical format: `<provider_ns>:<key_name>:v<positive_int>` (max 128 chars).
 * Strictly forbids plaintext key material, passwords, tokens, or control characters.
 */
final class CmKeyMetadata
{
    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_DECRYPT_ONLY = 'DECRYPT_ONLY';
    public const STATUS_ROTATING = 'ROTATING';
    public const STATUS_REVOKED = 'REVOKED';
    public const STATUS_RETIRED = 'RETIRED';

    /** @var string[] */
    public const VALID_STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_DECRYPT_ONLY,
        self::STATUS_ROTATING,
        self::STATUS_REVOKED,
        self::STATUS_RETIRED,
    ];

    public const ARTIFACT_KEY_ID_REGEX = '/^[a-z0-9][a-z0-9_-]{1,31}:[a-zA-Z0-9._-]{2,64}:v([1-9][0-9]{0,8})$/';

    public function __construct(
        public readonly string $artifactKeyId,
        public readonly string $providerNamespace,
        public readonly string $keyName,
        public readonly int $version,
        public readonly string $status,
        public readonly string $createdAtIso,
        public readonly ?string $rotatedAtIso = null,
        public readonly ?string $revokedAtIso = null
    ) {
        self::assertValidArtifactKeyId($artifactKeyId);
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new CmKeyProviderException("Invalid key lifecycle status: {$status}");
        }
        if ($version <= 0) {
            throw new CmKeyProviderException('Key version must be a positive integer.');
        }
    }

    /**
     * @return array{provider_namespace:string,key_name:string,version:int}
     */
    public static function parseArtifactKeyId(string $artifactKeyId): array
    {
        self::assertValidArtifactKeyId($artifactKeyId);
        $parts = explode(':', $artifactKeyId);
        return [
            'provider_namespace' => $parts[0],
            'key_name' => $parts[1],
            'version' => (int) substr($parts[2], 1),
        ];
    }

    public static function assertValidArtifactKeyId(string $artifactKeyId): void
    {
        $trimmed = trim($artifactKeyId);
        if ($trimmed === '' || $trimmed !== $artifactKeyId || strlen($trimmed) > 128) {
            throw new CmKeyProviderException('Invalid artifact_key_id: empty, padded, or exceeds 128 chars.');
        }
        if (preg_match('/(password|secret|token|bearer|key=)/i', $trimmed)) {
            throw new CmKeyProviderException('Invalid artifact_key_id: forbidden credential-like substring.');
        }
        if (!preg_match(self::ARTIFACT_KEY_ID_REGEX, $trimmed)) {
            throw new CmKeyProviderException("Invalid artifact_key_id format (expected <provider>:<key>:v<N>): {$trimmed}");
        }
    }

    public function canWrap(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function canUnwrap(): bool
    {
        return in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_DECRYPT_ONLY, self::STATUS_ROTATING], true);
    }

    /**
     * @return array<string,mixed>
     */
    public function toSafeAuditArray(): array
    {
        return [
            'artifact_key_id' => $this->artifactKeyId,
            'provider_namespace' => $this->providerNamespace,
            'key_name' => $this->keyName,
            'version' => $this->version,
            'status' => $this->status,
            'created_at' => $this->createdAtIso,
            'rotated_at' => $this->rotatedAtIso,
            'revoked_at' => $this->revokedAtIso,
        ];
    }
}
