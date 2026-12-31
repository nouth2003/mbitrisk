<?php
declare(strict_types=1);

namespace Cm;

require_once __DIR__ . '/CmExternalKmsTransportInterface.php';

/**
 * Self-Hosted OpenBao / HashiCorp Vault Transit Engine KMS Transport (Gate G4).
 *
 * Strictly MBIT-controlled infrastructure transport:
 * - Uses native PHP 8.3 curl over HTTPS TLS 1.2/1.3 (zero plaintext HTTP).
 * - KEKs are generated and retained exclusively inside OpenBao/Vault Transit (non-exportable).
 * - Enforces pinned key version matching against canonical `vault-transit:<key>:v<N>`.
 * - Sanitizes all HTTP/cURL errors to guarantee zero token or plaintext key leakage.
 */
final class CmVaultTransitKmsTransport implements CmExternalKmsTransportInterface
{
    private string $mountPath;
    private ?string $caCertPath;

    public function __construct(string $mountPath = 'transit', ?string $caCertPath = null)
    {
        $cleanMount = trim($mountPath, "/ \t\n\r");
        if ($cleanMount === '' || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $cleanMount)) {
            throw new CmKeyProviderException('Invalid Vault/OpenBao transit mount path.');
        }
        if ($caCertPath !== null && $caCertPath !== '') {
            if (!is_file($caCertPath) || is_link($caCertPath)) {
                throw new CmKeyProviderException('Configured TLS CA certificate file is missing or is a symlink.');
            }
            $this->caCertPath = $caCertPath;
        } else {
            $this->caCertPath = null;
        }
        $this->mountPath = $cleanMount;
    }

    public function authenticate(CmExternalKeyProviderConfig $config): void
    {
        $res = $this->request($config, 'GET', '/v1/auth/token/lookup-self');
        if (!isset($res['data']) || !is_array($res['data'])) {
            throw new CmKeyProviderException('Vault/OpenBao token authentication failed.');
        }
    }

    public function healthCheck(CmExternalKeyProviderConfig $config): bool
    {
        // /v1/sys/health returns 200 when initialized, unsealed, and active (429/472/473 standby/DR; 501/503 uninit/sealed)
        $res = $this->request($config, 'GET', '/v1/sys/health', null, [200, 429, 472, 473]);
        if (empty($res['initialized']) || !empty($res['sealed'])) {
            throw new CmKeyProviderException('Vault/OpenBao is uninitialized or sealed (fail-closed).');
        }
        $this->authenticate($config);
        return true;
    }

    public function getActiveKeyMetadata(CmExternalKeyProviderConfig $config): CmKeyMetadata
    {
        $info = $this->fetchKeyInfo($config);
        $latest = (int) ($info['latest_version'] ?? 0);
        if ($latest <= 0) {
            throw new CmKeyProviderException('Transit key has no active version.');
        }
        return $this->buildMetadataForVersion($config, $info, $latest);
    }

    public function getKeyMetadata(CmExternalKeyProviderConfig $config, string $artifactKeyId): CmKeyMetadata
    {
        $parsed = CmKeyMetadata::parseArtifactKeyId($artifactKeyId);
        if ($parsed['provider_namespace'] !== 'vault-transit') {
            throw new CmKeyProviderException('Requested artifact_key_id provider_namespace must be vault-transit.');
        }
        if ($parsed['key_name'] !== $config->keyReference) {
            throw new CmKeyProviderException('Requested artifact_key_id does not match configured key_reference.');
        }
        $info = $this->fetchKeyInfo($config);
        $ver = $parsed['version'];
        $keysMap = is_array($info['keys'] ?? null) ? $info['keys'] : [];
        if (!isset($keysMap[(string) $ver])) {
            throw new CmKeyProviderException("Transit key version not found: {$artifactKeyId}");
        }
        return $this->buildMetadataForVersion($config, $info, $ver);
    }

    public function listKeyVersions(CmExternalKeyProviderConfig $config): array
    {
        $info = $this->fetchKeyInfo($config);
        $keysMap = is_array($info['keys'] ?? null) ? $info['keys'] : [];
        $out = [];
        foreach (array_keys($keysMap) as $vStr) {
            $v = (int) $vStr;
            if ($v > 0) {
                $out[] = $this->buildMetadataForVersion($config, $info, $v);
            }
        }
        usort($out, static fn(CmKeyMetadata $a, CmKeyMetadata $b): int => $a->version <=> $b->version);
        return $out;
    }

    public function wrapDek(CmExternalKeyProviderConfig $config, #[\SensitiveParameter] string $plaintextDek, string $artifactKeyId): string
    {
        $parsed = CmKeyMetadata::parseArtifactKeyId($artifactKeyId);
        if ($parsed['provider_namespace'] !== 'vault-transit') {
            throw new CmKeyProviderException('Wrap provider_namespace must be vault-transit.');
        }
        if ($parsed['key_name'] !== $config->keyReference) {
            throw new CmKeyProviderException('Wrap key_name mismatch against configured key_reference.');
        }
        $payload = [
            'plaintext' => base64_encode($plaintextDek),
            'key_version' => $parsed['version'],
        ];
        $res = $this->request($config, 'POST', "/v1/{$this->mountPath}/encrypt/" . rawurlencode($config->keyReference), $payload);
        $ciphertext = (string) ($res['data']['ciphertext'] ?? '');
        $expectedPrefix = 'vault:v' . $parsed['version'] . ':';
        if ($ciphertext === '' || !str_starts_with($ciphertext, $expectedPrefix)) {
            throw new CmKeyProviderException('Vault/OpenBao transit wrap returned unexpected ciphertext version.');
        }
        return $ciphertext;
    }

    public function unwrapDek(CmExternalKeyProviderConfig $config, string $wrappedDekB64, string $artifactKeyId): string
    {
        $parsed = CmKeyMetadata::parseArtifactKeyId($artifactKeyId);
        if ($parsed['provider_namespace'] !== 'vault-transit') {
            throw new CmKeyProviderException('Unwrap provider_namespace must be vault-transit.');
        }
        if ($parsed['key_name'] !== $config->keyReference) {
            throw new CmKeyProviderException('Unwrap key_name mismatch against configured key_reference.');
        }
        $expectedPrefix = 'vault:v' . $parsed['version'] . ':';
        if (!str_starts_with($wrappedDekB64, $expectedPrefix)) {
            throw new CmKeyProviderException('Wrapped DEK version prefix does not match pinned artifact_key_id.');
        }
        $res = $this->request($config, 'POST', "/v1/{$this->mountPath}/decrypt/" . rawurlencode($config->keyReference), [
            'ciphertext' => $wrappedDekB64,
        ]);
        $ptB64 = (string) ($res['data']['plaintext'] ?? '');
        $dek = base64_decode($ptB64, true);
        if (!is_string($dek) || strlen($dek) !== 32) {
            throw new CmKeyProviderException('Vault/OpenBao transit unwrap returned invalid DEK.');
        }
        return $dek;
    }

    public function rotateKey(CmExternalKeyProviderConfig $config, int $actorUserId, string $reason): CmKeyMetadata
    {
        $this->request($config, 'POST', "/v1/{$this->mountPath}/keys/" . rawurlencode($config->keyReference) . '/rotate', null);
        return $this->getActiveKeyMetadata($config);
    }

    /**
     * @return array<string,mixed>
     */
    private function fetchKeyInfo(CmExternalKeyProviderConfig $config): array
    {
        $res = $this->request($config, 'GET', "/v1/{$this->mountPath}/keys/" . rawurlencode($config->keyReference));
        $data = $res['data'] ?? null;
        if (!is_array($data)) {
            throw new CmKeyProviderException('Transit key metadata missing from Vault/OpenBao response.');
        }
        if (($data['exportable'] ?? true) !== false || ($data['allow_plaintext_backup'] ?? true) !== false) {
            throw new CmKeyProviderException('FAIL-CLOSED: Transit key must be non-exportable with plaintext backup disabled.');
        }
        return $data;
    }

    /**
     * @param array<string,mixed> $info
     */
    private function buildMetadataForVersion(CmExternalKeyProviderConfig $config, array $info, int $version): CmKeyMetadata
    {
        $latest = (int) ($info['latest_version'] ?? 0);
        $minDec = (int) ($info['min_decryption_version'] ?? 1);
        $minEnc = (int) ($info['min_encryption_version'] ?? 0);

        if ($version < $minDec) {
            $status = CmKeyMetadata::STATUS_REVOKED;
        } elseif ($version === $latest && ($minEnc === 0 || $version >= $minEnc)) {
            $status = CmKeyMetadata::STATUS_ACTIVE;
        } else {
            $status = CmKeyMetadata::STATUS_DECRYPT_ONLY;
        }

        $keysMap = is_array($info['keys'] ?? null) ? $info['keys'] : [];
        $rawCreated = $keysMap[(string) $version] ?? null;
        $createdIso = is_int($rawCreated) ? gmdate('c', $rawCreated) : (is_string($rawCreated) && $rawCreated !== '' ? $rawCreated : gmdate('c'));

        $artifactKeyId = "vault-transit:{$config->keyReference}:v{$version}";
        return new CmKeyMetadata(
            $artifactKeyId,
            'vault-transit',
            $config->keyReference,
            $version,
            $status,
            $createdIso
        );
    }

    /**
     * @param array<string,mixed>|null $jsonBody
     * @param int[] $allowedStatuses
     * @return array<string,mixed>
     */
    private function request(
        CmExternalKeyProviderConfig $config,
        string $method,
        string $path,
        ?array $jsonBody = null,
        array $allowedStatuses = [200, 204]
    ): array {
        if (!function_exists('curl_init')) {
            throw new CmKeyProviderException('PHP curl extension is required for Vault/OpenBao transport.');
        }
        $base = rtrim($config->endpointOrRegion, '/');
        if (!str_starts_with(strtolower($base), 'https://')) {
            throw new CmKeyProviderException('FAIL-CLOSED: Vault/OpenBao endpoint must use https://.');
        }
        $url = $base . $path;

        $ch = curl_init($url);
        if ($ch === false) {
            throw new CmKeyProviderException('Failed to initialize HTTP client.');
        }
        try {
            $headers = [
                'X-Vault-Token: ' . $config->getRuntimeCredential(),
                'Accept: application/json',
            ];
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_CONNECTTIMEOUT_MS => $config->timeoutMs,
                CURLOPT_TIMEOUT_MS => $config->timeoutMs,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => $headers,
            ];
            if ($this->caCertPath !== null) {
                $opts[CURLOPT_CAINFO] = $this->caCertPath;
            }
            if ($jsonBody !== null) {
                $encoded = json_encode($jsonBody, JSON_UNESCAPED_SLASHES);
                if (!is_string($encoded)) {
                    throw new CmKeyProviderException('Failed to encode transit request payload.');
                }
                $headers[] = 'Content-Type: application/json';
                $opts[CURLOPT_HTTPHEADER] = $headers;
                $opts[CURLOPT_POSTFIELDS] = $encoded;
            }
            curl_setopt_array($ch, $opts);

            $resp = curl_exec($ch);
            if ($resp === false) {
                $errno = curl_errno($ch);
                throw new CmKeyProviderException("Vault/OpenBao transport communication error (curl errno {$errno}).");
            }
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (!in_array($httpCode, $allowedStatuses, true)) {
                if ($httpCode === 403) {
                    throw new CmKeyProviderException('Vault/OpenBao authorization denied (HTTP 403).');
                }
                if ($httpCode === 503) {
                    throw new CmKeyProviderException('Vault/OpenBao sealed or unavailable (HTTP 503).');
                }
                throw new CmKeyProviderException("Vault/OpenBao request failed with HTTP {$httpCode}.");
            }
            if ($httpCode === 204 || $resp === '') {
                return [];
            }
            $decoded = json_decode((string) $resp, true);
            if (!is_array($decoded)) {
                throw new CmKeyProviderException('Vault/OpenBao returned non-JSON response.');
            }
            return $decoded;
        } finally {
            curl_close($ch);
        }
    }
}
