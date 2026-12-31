<?php
declare(strict_types=1);

namespace Cm;

/**
 * Low-Level External KMS/HSM/Vault Transport Boundary (Gate G4).
 *
 * Concrete vendor transports (Vault Transit HTTP/TLS, AWS KMS SDK, GCP KMS, PKCS#11 HSM)
 * implement this interface without modifying CmProductionKeyProviderAdapter or CmOptionCSnapshotService.
 */
interface CmExternalKmsTransportInterface
{
    public function authenticate(CmExternalKeyProviderConfig $config): void;

    public function healthCheck(CmExternalKeyProviderConfig $config): bool;

    public function getActiveKeyMetadata(CmExternalKeyProviderConfig $config): CmKeyMetadata;

    public function getKeyMetadata(CmExternalKeyProviderConfig $config, string $artifactKeyId): CmKeyMetadata;

    /**
     * @return CmKeyMetadata[]
     */
    public function listKeyVersions(CmExternalKeyProviderConfig $config): array;

    public function wrapDek(CmExternalKeyProviderConfig $config, #[\SensitiveParameter] string $plaintextDek, string $artifactKeyId): string;

    public function unwrapDek(CmExternalKeyProviderConfig $config, string $wrappedDekB64, string $artifactKeyId): string;

    public function rotateKey(CmExternalKeyProviderConfig $config, int $actorUserId, string $reason): CmKeyMetadata;
}
