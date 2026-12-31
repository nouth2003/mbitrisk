<?php
declare(strict_types=1);

namespace Cm;

use PDO;

require_once __DIR__ . '/CmProductionKeyProviderAdapter.php';
require_once __DIR__ . '/CmVaultTransitKmsTransport.php';

/**
 * Authoritative Key Provider Factory (Gate G4).
 *
 * Enforces strict separation between production and isolated test environments:
 * - Production mode (`CM_KEY_PROVIDER_MODE=production` or `mbriskdata`) NEVER allows CmLocalTestKeyProvider.
 * - Fails closed when no external production key provider is configured (zero silent fallback).
 */
final class CmKeyProviderFactory
{
    public const MODE_PRODUCTION = 'production';
    public const MODE_TEST = 'test';

    public static function createProduction(
        ?CmExternalKeyProviderConfig $config,
        ?CmExternalKmsTransportInterface $transport,
        ?PDO $auditDb = null,
        int $actorUserId = 0
    ): CmProductionKeyProviderInterface {
        if ($config === null || $transport === null) {
            throw new CmKeyProviderException(
                'FAIL-CLOSED: Production Key Provider is not configured (Gate G4 — external KMS/HSM/Vault selection & provisioning required).'
            );
        }
        return new CmProductionKeyProviderAdapter($config, $transport, $auditDb, $actorUserId);
    }

    public static function resolveFromEnvironment(
        ?PDO $db = null,
        ?string $modeOverride = null,
        ?string $testKeyringPath = null
    ): CmSnapshotKeyProviderInterface {
        $activeDb = $db !== null ? (string) $db->query('SELECT DATABASE()')->fetchColumn() : (string) (getenv('DB_DATABASE') ?: '');
        $mode = strtolower(trim((string) ($modeOverride ?? (getenv('CM_KEY_PROVIDER_MODE') ?: self::MODE_PRODUCTION))));

        if ($activeDb === 'mbriskdata' && $mode !== self::MODE_PRODUCTION) {
            throw new CmKeyProviderException('FAIL-CLOSED: Non-production key provider mode is strictly prohibited on mbriskdata.');
        }

        if ($mode === self::MODE_TEST) {
            return new CmLocalTestKeyProvider($db, $testKeyringPath);
        }

        if ($mode !== self::MODE_PRODUCTION) {
            throw new CmKeyProviderException("FAIL-CLOSED: Unsupported CM_KEY_PROVIDER_MODE '{$mode}'.");
        }

        $providerType = strtolower(trim((string) (getenv('CM_KMS_PROVIDER_TYPE') ?: '')));
        if ($providerType === '') {
            throw new CmKeyProviderException(
                'FAIL-CLOSED: Production Key Provider is unconfigured (CM_KMS_PROVIDER_TYPE missing; Gate G4 pending Owner provider selection).'
            );
        }
        if ($providerType === 'local_test' || $providerType === 'test' || $providerType === 'mock') {
            throw new CmKeyProviderException('FAIL-CLOSED: Test/mock key provider cannot be configured in production mode.');
        }

        if ($providerType === 'vault_transit') {
            $endpoint = trim((string) (getenv('CM_KMS_ENDPOINT') ?: ''));
            $keyRef = trim((string) (getenv('CM_KMS_KEY_REFERENCE') ?: ''));
            $serviceId = trim((string) (getenv('CM_KMS_SERVICE_IDENTITY') ?: ''));
            $authMech = trim((string) (getenv('CM_KMS_AUTH_MECHANISM') ?: 'approle_secret_file'));
            $credFile = trim((string) (getenv('CM_KMS_CREDENTIAL_FILE') ?: ''));
            $mount = trim((string) (getenv('CM_KMS_TRANSIT_MOUNT') ?: 'transit'));
            $caCert = trim((string) (getenv('CM_KMS_CA_CERT_FILE') ?: ''));
            $timeoutMs = (int) (getenv('CM_KMS_TIMEOUT_MS') ?: 3000);

            $cfg = new CmExternalKeyProviderConfig(
                'vault_transit',
                $endpoint,
                $keyRef,
                $serviceId,
                $authMech,
                $timeoutMs,
                ['max_attempts' => 2, 'backoff_ms' => 100],
                ['pin_version_in_aad' => true, 'retain_decrypt_only' => true],
                ['require_dual_control' => true, 'max_age_days' => 365],
                ['require_dual_control' => true, 'allow_plaintext_export' => false],
                $credFile !== '' ? $credFile : null
            );
            $transport = new CmVaultTransitKmsTransport($mount, $caCert !== '' ? $caCert : null);
            return new CmProductionKeyProviderAdapter($cfg, $transport, $db, 0);
        }

        throw new CmKeyProviderException(
            "FAIL-CLOSED: Production transport for '{$providerType}' is not yet provisioned (Gate G4 pending Owner provisioning)."
        );
    }
}
