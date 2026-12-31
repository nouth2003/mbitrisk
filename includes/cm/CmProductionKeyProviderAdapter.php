<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use Throwable;

require_once __DIR__ . '/CmProductionKeyProviderInterface.php';
require_once __DIR__ . '/CmExternalKeyProviderConfig.php';
require_once __DIR__ . '/CmExternalKmsTransportInterface.php';
require_once __DIR__ . '/CmAuditService.php';

/**
 * Provider-Agnostic Production Key Provider Adapter (Gate G4).
 *
 * Guarantees:
 * - Strict fail-closed behavior on outage, timeout, auth failure, revocation, or version mismatch.
 * - Never falls back to plaintext storage or CmLocalTestKeyProvider.
 * - Never logs or exposes plaintext keys, wrapped DEKs, or provider credentials.
 * - Records sanitized audit events into cm_audit_log when DB handle is supplied.
 */
final class CmProductionKeyProviderAdapter implements CmProductionKeyProviderInterface
{
    public function __construct(
        private readonly CmExternalKeyProviderConfig $config,
        private readonly CmExternalKmsTransportInterface $transport,
        private readonly ?PDO $auditDb = null,
        private readonly int $actorUserId = 0
    ) {
        try {
            $this->transport->authenticate($this->config);
        } catch (Throwable $e) {
            $this->recordAudit('KEY_PROVIDER_AUTH_FAILED', ['provider_type' => $this->config->providerType]);
            throw new CmKeyProviderException('External key provider authentication failed (fail-closed).');
        }
    }

    public function getProviderType(): string
    {
        return $this->config->providerType;
    }

    public function validateHealth(): array
    {
        try {
            $ok = $this->transport->healthCheck($this->config);
            if (!$ok) {
                throw new CmKeyProviderException('Provider health check returned unhealthy.');
            }
            $active = $this->transport->getActiveKeyMetadata($this->config);
            if (!$active->canWrap()) {
                throw new CmKeyProviderException("Active key {$active->artifactKeyId} is not wrap-capable ({$active->status}).");
            }
            $res = [
                'ok' => true,
                'provider_type' => $this->config->providerType,
                'active_key_id' => $active->artifactKeyId,
                'checked_at' => gmdate('c'),
            ];
            $this->recordAudit('KEY_PROVIDER_HEALTH_CHECK', $res);
            return $res;
        } catch (Throwable $e) {
            $this->recordAudit('KEY_PROVIDER_UNAVAILABLE', ['provider_type' => $this->config->providerType]);
            if ($e instanceof CmKeyProviderException) {
                throw $e;
            }
            throw new CmKeyProviderException('External key provider unavailable during health check.');
        }
    }

    public function getActiveKeyId(): string
    {
        $meta = $this->transport->getActiveKeyMetadata($this->config);
        if ($meta->status === CmKeyMetadata::STATUS_REVOKED) {
            throw new CmKeyRevokedException("Active key {$meta->artifactKeyId} is revoked.");
        }
        if (!$meta->canWrap()) {
            throw new CmKeyProviderException("Active key {$meta->artifactKeyId} is not wrap-capable ({$meta->status}).");
        }
        return $meta->artifactKeyId;
    }

    public function getKeyMetadata(string $keyId): CmKeyMetadata
    {
        CmKeyMetadata::assertValidArtifactKeyId($keyId);
        return $this->transport->getKeyMetadata($this->config, $keyId);
    }

    public function validateKeyVersion(string $keyId, bool $requireWrapCapable = false): CmKeyMetadata
    {
        $meta = $this->getKeyMetadata($keyId);
        if ($meta->artifactKeyId !== $keyId) {
            throw new CmKeyProviderException('Key version mismatch between requested and returned metadata.');
        }
        if ($meta->status === CmKeyMetadata::STATUS_REVOKED) {
            throw new CmKeyRevokedException("Key version {$keyId} is revoked.");
        }
        if ($meta->status === CmKeyMetadata::STATUS_RETIRED) {
            throw new CmKeyProviderException("Key version {$keyId} is retired.");
        }
        if ($requireWrapCapable && !$meta->canWrap()) {
            throw new CmKeyProviderException("Key version {$keyId} is not wrap-capable ({$meta->status}).");
        }
        if (!$requireWrapCapable && !$meta->canUnwrap()) {
            throw new CmKeyProviderException("Key version {$keyId} is not unwrap-capable ({$meta->status}).");
        }
        return $meta;
    }

    public function isKeyRevoked(string $keyId): bool
    {
        CmKeyMetadata::assertValidArtifactKeyId($keyId);
        $meta = $this->transport->getKeyMetadata($this->config, $keyId);
        return $meta->status === CmKeyMetadata::STATUS_REVOKED;
    }

    public function listKeyVersions(): array
    {
        return $this->transport->listKeyVersions($this->config);
    }

    public function wrapDek(#[\SensitiveParameter] string $plaintextDek, string $keyId): string
    {
        if (strlen($plaintextDek) !== 32) {
            throw new CmKeyProviderException('Plaintext DEK must be exactly 32 bytes (256 bits).');
        }
        $this->validateKeyVersion($keyId, true);
        try {
            $wrapped = $this->transport->wrapDek($this->config, $plaintextDek, $keyId);
            if ($wrapped === '' || hash_equals($wrapped, $plaintextDek) || hash_equals($wrapped, base64_encode($plaintextDek))) {
                throw new CmKeyProviderException('Provider returned invalid or plaintext DEK (fail-closed).');
            }
            return $wrapped;
        } catch (CmKeyProviderException $e) {
            $this->recordAudit('KEY_WRAP_FAILED', ['provider_type' => $this->config->providerType, 'artifact_key_id' => $keyId]);
            throw $e;
        } catch (Throwable $e) {
            $this->recordAudit('KEY_WRAP_FAILED', ['provider_type' => $this->config->providerType, 'artifact_key_id' => $keyId]);
            throw new CmKeyProviderException('External DEK wrap failed (fail-closed).');
        }
    }

    public function unwrapDek(string $wrappedDekB64, string $keyId): string
    {
        if (trim($wrappedDekB64) === '') {
            throw new CmKeyProviderException('Wrapped DEK must be non-empty.');
        }
        $this->validateKeyVersion($keyId, false);
        try {
            $dek = $this->transport->unwrapDek($this->config, $wrappedDekB64, $keyId);
            if (strlen($dek) !== 32) {
                throw new CmKeyProviderException('Unwrapped DEK length invalid.');
            }
            return $dek;
        } catch (CmKeyProviderException $e) {
            $this->recordAudit('KEY_UNWRAP_FAILED', ['provider_type' => $this->config->providerType, 'artifact_key_id' => $keyId]);
            throw $e;
        } catch (Throwable $e) {
            $this->recordAudit('KEY_UNWRAP_FAILED', ['provider_type' => $this->config->providerType, 'artifact_key_id' => $keyId]);
            throw new CmKeyProviderException('External DEK unwrap failed (fail-closed).');
        }
    }

    public function rotateKey(int $actorUserId, string $reason): CmKeyMetadata
    {
        if ($actorUserId <= 0 || trim($reason) === '') {
            throw new CmKeyProviderException('Authorized actorUserId and non-empty reason are required for key rotation.');
        }
        $prevActive = $this->transport->getActiveKeyMetadata($this->config);
        $this->recordAudit('KEY_ROTATION_STARTED', [
            'provider_type' => $this->config->providerType,
            'previous_key_id' => $prevActive->artifactKeyId,
            'reason' => substr(trim($reason), 0, 255),
        ], $actorUserId);

        $newMeta = $this->transport->rotateKey($this->config, $actorUserId, $reason);
        if ($newMeta->version <= $prevActive->version) {
            throw new CmKeyProviderException('Rotation did not produce a strictly newer key version.');
        }
        $this->recordAudit('KEY_ROTATION_COMPLETED', [
            'provider_type' => $this->config->providerType,
            'previous_key_id' => $prevActive->artifactKeyId,
            'new_key_id' => $newMeta->artifactKeyId,
            'new_version' => $newMeta->version,
        ], $actorUserId);
        return $newMeta;
    }

    public function canRetireKey(string $keyId, callable $dependencyCounter): bool
    {
        CmKeyMetadata::assertValidArtifactKeyId($keyId);
        $deps = (int) $dependencyCounter($keyId);
        if ($deps > 0) {
            $this->recordAudit('KEY_RETIREMENT_BLOCKED', [
                'provider_type' => $this->config->providerType,
                'artifact_key_id' => $keyId,
                'dependent_artifact_count' => $deps,
            ]);
            return false;
        }
        return true;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function recordAudit(string $action, array $payload, ?int $actorOverride = null): void
    {
        if ($this->auditDb === null) {
            return;
        }
        try {
            CmAuditService::record(
                $this->auditDb,
                'KEY_PROVIDER',
                0,
                $action,
                max(0, $actorOverride ?? $this->actorUserId),
                null,
                $payload
            );
        } catch (Throwable $e) {
            // Never leak secrets via audit failure
        }
    }
}
