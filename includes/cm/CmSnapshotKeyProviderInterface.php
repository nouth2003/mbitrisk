<?php
declare(strict_types=1);

namespace Cm;

use RuntimeException;

class CmKeyProviderException extends RuntimeException {}
class CmKeyRevokedException extends CmKeyProviderException {}
class CmCryptoVerificationException extends RuntimeException {}

/**
 * Provider-agnostic External Key Management Interface (Plan 03 Doc 05 §5.3.1, OPEN-KMS-01).
 *
 * Production KMS/HSM/isolated-key-file provider selection remains deferred to Gate G4.
 */
interface CmSnapshotKeyProviderInterface
{
    public function getActiveKeyId(): string;
    public function isKeyRevoked(string $keyId): bool;
    public function wrapDek(string $plaintextDek, string $keyId): string;
    public function unwrapDek(string $wrappedDekB64, string $keyId): string;
}

/**
 * Isolated Test-Only Key Provider (NEVER for production; zero hardcoded keys).
 *
 * AUD-04 Isolation Guard:
 * - Requires explicit CM_ALLOW_LOCAL_TEST_KEY_PROVIDER=1 environment flag.
 * - Verifies active DB is in the explicit isolated test allowlist (rejects mbriskdata fail-closed).
 * - Optionally persists synthetic test keys to a non-webroot 0600 keyring file for cross-process tests.
 */
final class CmLocalTestKeyProvider implements CmSnapshotKeyProviderInterface
{
    /** @var string[] */
    public const ALLOWED_TEST_DATABASES = ['mbrisk_test123', 'mbrisk_recon_drill_20261225'];

    /** @var array<string,string> */
    private array $keks = [];
    /** @var array<string,bool> */
    private array $revoked = [];
    private string $activeKeyId = '';
    private bool $unavailable = false;
    private ?string $keyringPath = null;

    public function __construct(?\PDO $db = null, ?string $keyringPath = null)
    {
        self::assertTestEnvironmentAllowed($db);
        if ($keyringPath !== null) {
            $realWebroot = realpath(__DIR__ . '/../../') ?: '';
            $normPath = $keyringPath;
            if ($realWebroot !== '' && str_starts_with($normPath, $realWebroot)) {
                throw new CmKeyProviderException('Refusing to load/store test keyring inside webroot.');
            }
            $this->keyringPath = $keyringPath;
            if (is_file($keyringPath)) {
                $raw = json_decode((string) file_get_contents($keyringPath), true);
                if (is_array($raw)) {
                    foreach (($raw['keks'] ?? []) as $kid => $b64) {
                        $bin = base64_decode((string) $b64, true);
                        if (is_string($bin) && strlen($bin) === 32) {
                            $this->keks[(string) $kid] = $bin;
                        }
                    }
                    $this->revoked = is_array($raw['revoked'] ?? null) ? $raw['revoked'] : [];
                    $this->activeKeyId = (string) ($raw['activeKeyId'] ?? '');
                }
            }
        }
    }

    public static function assertTestEnvironmentAllowed(?\PDO $db = null): void
    {
        $flag = (string) (getenv('CM_ALLOW_LOCAL_TEST_KEY_PROVIDER') ?: '');
        if ($flag !== '1') {
            throw new CmKeyProviderException('FAIL-CLOSED: CmLocalTestKeyProvider requires explicit CM_ALLOW_LOCAL_TEST_KEY_PROVIDER=1.');
        }
        $envDb = (string) (getenv('DB_DATABASE') ?: '');
        $activeDb = $db !== null ? (string) $db->query('SELECT DATABASE()')->fetchColumn() : $envDb;
        if ($activeDb === '' || $activeDb === 'mbriskdata') {
            throw new CmKeyProviderException("FAIL-CLOSED: CmLocalTestKeyProvider is strictly prohibited on database '{$activeDb}'.");
        }
        $allowed = in_array($activeDb, self::ALLOWED_TEST_DATABASES, true) || str_starts_with($activeDb, 'mbrisk_drill_');
        if (!$allowed) {
            throw new CmKeyProviderException("FAIL-CLOSED: Database '{$activeDb}' is not in the isolated test allowlist.");
        }
    }

    private function persistKeyring(): void
    {
        if ($this->keyringPath === null) {
            return;
        }
        $encoded = [];
        foreach ($this->keks as $kid => $bin) {
            $encoded[$kid] = base64_encode($bin);
        }
        file_put_contents($this->keyringPath, json_encode([
            'activeKeyId' => $this->activeKeyId,
            'revoked' => $this->revoked,
            'keks' => $encoded,
        ]), LOCK_EX);
        @chmod($this->keyringPath, 0600);
    }

    public function registerKey(string $keyId, string $raw32ByteKey, bool $setActive = true): void
    {
        if (strlen($raw32ByteKey) !== 32) {
            throw new CmKeyProviderException('KEK must be exactly 32 bytes (256 bits).');
        }
        $this->keks[$keyId] = $raw32ByteKey;
        $this->revoked[$keyId] = false;
        if ($setActive || $this->activeKeyId === '') {
            $this->activeKeyId = $keyId;
        }
        $this->persistKeyring();
    }

    public function rotateActiveKey(string $newKeyId, string $newRaw32ByteKey): string
    {
        $old = $this->activeKeyId;
        $this->registerKey($newKeyId, $newRaw32ByteKey, true);
        return $old;
    }

    public function revokeKey(string $keyId): void
    {
        $this->revoked[$keyId] = true;
        $this->persistKeyring();
    }

    public function setUnavailable(bool $down): void
    {
        $this->unavailable = $down;
    }

    public function getActiveKeyId(): string
    {
        if ($this->unavailable) {
            throw new CmKeyProviderException('Key provider unavailable.');
        }
        if ($this->activeKeyId === '' || !isset($this->keks[$this->activeKeyId])) {
            throw new CmKeyProviderException('No active KEK configured.');
        }
        if ($this->isKeyRevoked($this->activeKeyId)) {
            throw new CmKeyRevokedException("Active KEK {$this->activeKeyId} is revoked.");
        }
        return $this->activeKeyId;
    }

    public function isKeyRevoked(string $keyId): bool
    {
        return !empty($this->revoked[$keyId]);
    }

    public function wrapDek(string $plaintextDek, string $keyId): string
    {
        if ($this->unavailable) {
            throw new CmKeyProviderException('Key provider unavailable during wrap.');
        }
        if (!isset($this->keks[$keyId])) {
            throw new CmKeyProviderException("KEK not found: {$keyId}");
        }
        if ($this->isKeyRevoked($keyId)) {
            throw new CmKeyRevokedException("KEK revoked: {$keyId}");
        }
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plaintextDek, 'aes-256-gcm', $this->keks[$keyId], OPENSSL_RAW_DATA, $iv, $tag, "WRAP:{$keyId}", 16);
        if ($ct === false || strlen($tag) !== 16) {
            throw new CmKeyProviderException('DEK wrapping failed.');
        }
        return base64_encode($iv . $tag . $ct);
    }

    public function unwrapDek(string $wrappedDekB64, string $keyId): string
    {
        if ($this->unavailable) {
            throw new CmKeyProviderException('Key provider unavailable during unwrap.');
        }
        if (!isset($this->keks[$keyId])) {
            throw new CmKeyProviderException("KEK not found: {$keyId}");
        }
        if ($this->isKeyRevoked($keyId)) {
            throw new CmKeyRevokedException("KEK revoked: {$keyId}");
        }
        $raw = base64_decode($wrappedDekB64, true);
        if ($raw === false || strlen($raw) < 29) {
            throw new CmKeyProviderException('Malformed wrapped DEK.');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ct = substr($raw, 28);
        $dek = openssl_decrypt($ct, 'aes-256-gcm', $this->keks[$keyId], OPENSSL_RAW_DATA, $iv, $tag, "WRAP:{$keyId}");
        if ($dek === false || strlen($dek) !== 32) {
            throw new CmKeyProviderException('DEK unwrap authentication failed (wrong key or tampered wrapped DEK).');
        }
        return $dek;
    }
}
