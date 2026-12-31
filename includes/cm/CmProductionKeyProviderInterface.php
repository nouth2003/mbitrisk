<?php
declare(strict_types=1);

namespace Cm;

require_once __DIR__ . '/CmSnapshotKeyProviderInterface.php';
require_once __DIR__ . '/CmKeyMetadata.php';

/**
 * Extended Production Key Provider Contract (Gate G4).
 *
 * Backward-compatible extension of CmSnapshotKeyProviderInterface so existing
 * CmOptionCSnapshotService AES-256-GCM v1 envelope encryption & rewrap require zero format changes.
 */
interface CmProductionKeyProviderInterface extends CmSnapshotKeyProviderInterface
{
    public function getProviderType(): string;

    public function getKeyMetadata(string $keyId): CmKeyMetadata;

    /**
     * Validate provider connectivity, authentication, and active key readiness (fail-closed).
     *
     * @return array{ok:bool,provider_type:string,active_key_id:string,checked_at:string}
     */
    public function validateHealth(): array;

    public function validateKeyVersion(string $keyId, bool $requireWrapCapable = false): CmKeyMetadata;

    /**
     * @return CmKeyMetadata[]
     */
    public function listKeyVersions(): array;

    /**
     * Create a new key version in the external KMS and mark it ACTIVE while retaining prior versions as DECRYPT_ONLY.
     */
    public function rotateKey(int $actorUserId, string $reason): CmKeyMetadata;

    /**
     * Enforce dependency-safe key retirement: never retire a key version with active retained artifacts.
     *
     * @param callable(string):int $dependencyCounter Returns number of retained artifacts referencing $keyId
     */
    public function canRetireKey(string $keyId, callable $dependencyCounter): bool;
}
