<?php
declare(strict_types=1);

namespace Cm;

/**
 * Strict Fail-Closed External Key Provider Configuration Model (Gate G4 §4.4).
 *
 * - Separates provider type, endpoint/region, key reference, service identity, auth, timeout, retry, version, rotation, and recovery policies.
 * - Never embeds secrets in code; loads credentials only from 0600/0400 non-webroot secret files.
 * - Redacts credentials in __debugInfo() and safe summary exports.
 */
final class CmExternalKeyProviderConfig
{
    /** @var string[] */
    public const SUPPORTED_PRODUCTION_PROVIDERS = [
        'vault_transit',
        'aws_kms',
        'gcp_kms',
        'azure_keyvault',
        'hsm_pkcs11',
        'enterprise_kms',
    ];

    /** @var string[] */
    public const SUPPORTED_AUTH_MECHANISMS = [
        'mtls',
        'oidc_workload_identity',
        'iam_role',
        'approle_secret_file',
        'pkcs11_pin_file',
    ];

    private string $runtimeCredential = '';

    /**
     * @param array<string,mixed> $retryPolicy
     * @param array<string,mixed> $keyVersionPolicy
     * @param array<string,mixed> $rotationPolicy
     * @param array<string,mixed> $recoveryPolicy
     */
    public function __construct(
        public readonly string $providerType,
        public readonly string $endpointOrRegion,
        public readonly string $keyReference,
        public readonly string $serviceIdentity,
        public readonly string $authMechanism,
        public readonly int $timeoutMs = 3000,
        public readonly array $retryPolicy = ['max_attempts' => 2, 'backoff_ms' => 100],
        public readonly array $keyVersionPolicy = ['pin_version_in_aad' => true, 'retain_decrypt_only' => true],
        public readonly array $rotationPolicy = ['require_dual_control' => true, 'max_age_days' => 365],
        public readonly array $recoveryPolicy = ['require_dual_control' => true, 'allow_plaintext_export' => false],
        ?string $credentialFilePath = null,
        ?string $webrootPath = null
    ) {
        $pt = strtolower(trim($providerType));
        if ($pt === 'local_test' || $pt === 'test' || $pt === 'mock') {
            throw new CmKeyProviderException('FAIL-CLOSED: Test/mock provider type is strictly prohibited in production configuration.');
        }
        if (!in_array($pt, self::SUPPORTED_PRODUCTION_PROVIDERS, true)) {
            throw new CmKeyProviderException("FAIL-CLOSED: Unsupported production key provider type '{$providerType}'.");
        }
        if (trim($endpointOrRegion) === '') {
            throw new CmKeyProviderException('FAIL-CLOSED: Provider endpoint_or_region is required.');
        }
        if (str_starts_with(strtolower($endpointOrRegion), 'http://')) {
            throw new CmKeyProviderException('FAIL-CLOSED: Plaintext HTTP endpoint is prohibited; HTTPS TLS is mandatory.');
        }
        if (trim($keyReference) === '' || !preg_match('/^[a-zA-Z0-9._:-]{2,64}$/', $keyReference)) {
            throw new CmKeyProviderException('FAIL-CLOSED: Invalid or missing key_reference.');
        }
        if (trim($serviceIdentity) === '') {
            throw new CmKeyProviderException('FAIL-CLOSED: Valid service_identity is required.');
        }
        if (!in_array($authMechanism, self::SUPPORTED_AUTH_MECHANISMS, true)) {
            throw new CmKeyProviderException("FAIL-CLOSED: Unsupported auth_mechanism '{$authMechanism}'.");
        }
        if ($timeoutMs < 100 || $timeoutMs > 30000) {
            throw new CmKeyProviderException('FAIL-CLOSED: timeout_ms must be between 100 and 30000.');
        }
        if (!empty($recoveryPolicy['allow_plaintext_export'])) {
            throw new CmKeyProviderException('FAIL-CLOSED: Plaintext key export is permanently prohibited.');
        }

        if ($credentialFilePath !== null) {
            $this->runtimeCredential = self::loadSecretFile($credentialFilePath, $webrootPath);
        } elseif (in_array($authMechanism, ['approle_secret_file', 'pkcs11_pin_file', 'mtls'], true)) {
            throw new CmKeyProviderException("FAIL-CLOSED: Missing runtime credential file for auth_mechanism '{$authMechanism}'.");
        }
    }

    private static function loadSecretFile(string $path, ?string $webrootPath = null): string
    {
        if ($path === '' || !is_file($path) || is_link($path)) {
            throw new CmKeyProviderException('FAIL-CLOSED: Credential file missing or is a symlink.');
        }
        $real = realpath($path) ?: $path;
        $webroot = $webrootPath !== null ? (realpath($webrootPath) ?: $webrootPath) : (realpath(__DIR__ . '/../../') ?: '');
        $webrootNorm = rtrim($webroot, DIRECTORY_SEPARATOR);
        if ($webrootNorm !== '' && ($real === $webrootNorm || str_starts_with($real, $webrootNorm . DIRECTORY_SEPARATOR))) {
            throw new CmKeyProviderException('FAIL-CLOSED: Refusing to load provider credentials from inside webroot.');
        }
        $rawPerms = fileperms($path);
        if ($rawPerms === false || (($rawPerms & 0077) !== 0)) {
            throw new CmKeyProviderException('FAIL-CLOSED: Credential file permissions unreadable or too permissive (require 0600 or 0400).');
        }
        $raw = trim((string) file_get_contents($path));
        if (strlen($raw) < 16) {
            throw new CmKeyProviderException('FAIL-CLOSED: Provider credential is empty or below minimum length.');
        }
        return $raw;
    }

    public function getRuntimeCredential(): string
    {
        if ($this->runtimeCredential === '') {
            throw new CmKeyProviderException('FAIL-CLOSED: No runtime credential loaded.');
        }
        return $this->runtimeCredential;
    }

    /**
     * @return array<string,mixed>
     */
    public function toSafeArray(): array
    {
        return [
            'provider_type' => $this->providerType,
            'endpoint_or_region' => $this->endpointOrRegion,
            'key_reference' => $this->keyReference,
            'service_identity' => $this->serviceIdentity,
            'auth_mechanism' => $this->authMechanism,
            'timeout_ms' => $this->timeoutMs,
            'credential_loaded' => $this->runtimeCredential !== '',
        ];
    }

    /**
     * Prevent accidental secret exposure via var_dump / print_r / exception traces.
     *
     * @return array<string,mixed>
     */
    public function __debugInfo(): array
    {
        return $this->toSafeArray() + ['runtimeCredential' => '[REDACTED]'];
    }

    /**
     * Block serialization so runtime credentials can never be dumped in plaintext.
     *
     * @return array<string,mixed>
     */
    public function __serialize(): array
    {
        throw new CmKeyProviderException('FAIL-CLOSED: Refusing to serialize key provider configuration.');
    }
}
