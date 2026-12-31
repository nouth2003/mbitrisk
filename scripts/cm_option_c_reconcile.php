#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Option C Crash-Consistency Reconciliation CLI (Plan 03 Doc 05 §4 & §5.3.10).
 *
 * Strictly CLI-only; enforces zend.exception_ignore_args=1; never accepts secrets via CLI args.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI-only execution enforced.\n");
}
ini_set('zend.exception_ignore_args', '1');

require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/cm/CmAuditService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmCanonicalJsonService.php');
require_once realpath(__DIR__ . '/../includes/cm/CmSnapshotKeyProviderInterface.php');
require_once realpath(__DIR__ . '/../includes/cm/CmOptionCSnapshotService.php');

use Cm\CmLocalTestKeyProvider;
use Cm\CmOptionCSnapshotService;

$opts = getopt('', ['operation-id:', 'mode:', 'snapshot-dir:', 'correlation-id::', 'operator-auth-file::', 'auth-hmac-key-file::', 'test-keyring-file::', 'expected-issuer::', 'expected-audience::', 'jti-store-dir::']);
$operationId = trim((string) ($opts['operation-id'] ?? ''));
$mode = strtolower(trim((string) ($opts['mode'] ?? 'inspect')));
$snapshotDir = trim((string) ($opts['snapshot-dir'] ?? '/var/backups/mbrisk/cm_option_c_snapshots'));
$correlationId = trim((string) ($opts['correlation-id'] ?? ''));
$operatorAuthFile = trim((string) ($opts['operator-auth-file'] ?? ''));
$authHmacKeyFile = trim((string) ($opts['auth-hmac-key-file'] ?? ''));
$testKeyringFile = trim((string) ($opts['test-keyring-file'] ?? ''));
$expectedIssuer = trim((string) ($opts['expected-issuer'] ?? (getenv('CM_OPERATOR_AUTH_ISSUER') ?: '')));
$expectedAudience = trim((string) ($opts['expected-audience'] ?? (getenv('CM_OPERATOR_AUTH_AUDIENCE') ?: '')));
$jtiStoreDir = trim((string) ($opts['jti-store-dir'] ?? (getenv('CM_OPERATOR_JTI_STORE_DIR') ?: '')));
$actorId = 0;

if ($operationId === '') {
    fwrite(STDERR, "Usage: php scripts/cm_option_c_reconcile.php --operation-id=<uuid> --mode=<inspect|verify|reconcile> --snapshot-dir=<dir>\n");
    exit(2);
}

$realWebroot = realpath(__DIR__ . '/..') ?: '';
$assertSafeSecretPath = static function (string $path, string $label, bool $require0600 = false) use ($realWebroot): void {
    if ($path === '' || !is_file($path) || is_link($path)) {
        fwrite(STDERR, "FAIL-CLOSED: {$label} missing or symlink.\n");
        exit(2);
    }
    $real = realpath($path) ?: $path;
    if ($realWebroot !== '' && str_starts_with($real, $realWebroot)) {
        fwrite(STDERR, "FAIL-CLOSED: Refusing {$label} inside webroot.\n");
        exit(2);
    }
    if ($require0600) {
        $perms = fileperms($path) & 0777;
        if (($perms & 0077) !== 0) {
            fwrite(STDERR, "FAIL-CLOSED: {$label} permissions too permissive (require 0600/0400).\n");
            exit(2);
        }
    }
};

$db = db_open();
try {
    $keyProvider = null;
    if ($mode === 'verify' || $mode === 'reconcile') {
        if ($testKeyringFile !== '') {
            $assertSafeSecretPath($testKeyringFile, 'test-keyring-file', true);
            // Fails closed unless CM_ALLOW_LOCAL_TEST_KEY_PROVIDER=1 AND isolated test DB allowlist
            $keyProvider = new CmLocalTestKeyProvider($db, $testKeyringFile);
        } else {
            fwrite(STDERR, "FAIL-CLOSED: No configured CmSnapshotKeyProviderInterface available (OPEN-KMS-01 deferred to G4).\n");
            exit(2);
        }
    }

    if ($mode === 'reconcile') {
        // AUD-04 / AUD2-05: Strict fail-closed HMAC-SHA256 operator token verification + atomic jti replay protection
        $assertSafeSecretPath($operatorAuthFile, 'operator-auth-file', false);
        $assertSafeSecretPath($authHmacKeyFile, 'auth-hmac-key-file', true);
        if ($expectedIssuer === '' || $expectedAudience === '') {
            fwrite(STDERR, "FAIL-CLOSED: Trusted issuer (--expected-issuer / CM_OPERATOR_AUTH_ISSUER) and audience (--expected-audience / CM_OPERATOR_AUTH_AUDIENCE) must be explicitly configured.\n");
            exit(2);
        }

        $tokenRaw = trim((string) file_get_contents($operatorAuthFile));
        $hmacKey = trim((string) file_get_contents($authHmacKeyFile));
        if (strlen($hmacKey) < 32) {
            fwrite(STDERR, "FAIL-CLOSED: HMAC key too short.\n");
            exit(2);
        }
        $parts = explode('.', $tokenRaw);
        if (count($parts) !== 2) {
            fwrite(STDERR, "FAIL-CLOSED: Malformed operator auth token.\n");
            exit(2);
        }
        $payloadJson = base64_decode($parts[0], true);
        $sigHex = $parts[1];
        if (!is_string($payloadJson) || !preg_match('/^[a-f0-9]{64}$/i', $sigHex)) {
            fwrite(STDERR, "FAIL-CLOSED: Invalid operator token encoding or signature format.\n");
            exit(2);
        }
        // Pinned algorithm: HMAC-SHA256 with constant-time comparison
        $expectedSig = hash_hmac('sha256', $payloadJson, $hmacKey);
        if (!hash_equals($expectedSig, strtolower($sigHex))) {
            fwrite(STDERR, "FAIL-CLOSED: Invalid operator auth token signature.\n");
            exit(2);
        }
        $claims = json_decode($payloadJson, true);
        if (!is_array($claims)) {
            fwrite(STDERR, "FAIL-CLOSED: Invalid operator token claims.\n");
            exit(2);
        }
        // Optional alg claim if present must be pinned to HS256
        if (isset($claims['alg']) && (string) $claims['alg'] !== 'HS256') {
            fwrite(STDERR, "FAIL-CLOSED: Unsupported token algorithm.\n");
            exit(2);
        }
        // Mandatory positive integer sub (NEVER default to 1)
        $subRaw = $claims['sub'] ?? null;
        if (!is_int($subRaw) || $subRaw <= 0) {
            fwrite(STDERR, "FAIL-CLOSED: Mandatory positive integer 'sub' claim missing or invalid.\n");
            exit(2);
        }
        $actorId = $subRaw;

        // Mandatory exact issuer & audience
        $iss = (string) ($claims['iss'] ?? '');
        $aud = (string) ($claims['aud'] ?? '');
        if ($iss === '' || !hash_equals($expectedIssuer, $iss)) {
            fwrite(STDERR, "FAIL-CLOSED: Operator token issuer mismatch.\n");
            exit(2);
        }
        if ($aud === '' || !hash_equals($expectedAudience, $aud)) {
            fwrite(STDERR, "FAIL-CLOSED: Operator token audience mismatch.\n");
            exit(2);
        }

        // Mandatory exp, scope, op_id
        $exp = $claims['exp'] ?? null;
        if (!is_int($exp) || $exp <= time()) {
            fwrite(STDERR, "FAIL-CLOSED: Expired or invalid operator auth token 'exp'.\n");
            exit(2);
        }
        if (!hash_equals('cm:option_c:reconcile', (string) ($claims['scope'] ?? ''))) {
            fwrite(STDERR, "FAIL-CLOSED: Wrong operator token scope.\n");
            exit(2);
        }
        if (!hash_equals($operationId, (string) ($claims['op_id'] ?? ''))) {
            fwrite(STDERR, "FAIL-CLOSED: Operator token operation_id mismatch.\n");
            exit(2);
        }

        // Mandatory jti with durable, concurrency-safe O_CREAT|O_EXCL replay protection
        $jti = (string) ($claims['jti'] ?? '');
        if ($jti === '' || !preg_match('/^[A-Za-z0-9._-]{8,128}$/', $jti)) {
            fwrite(STDERR, "FAIL-CLOSED: Mandatory 'jti' claim missing or invalid format.\n");
            exit(2);
        }
        $jtiDir = $jtiStoreDir !== '' ? $jtiStoreDir : (dirname($authHmacKeyFile) . '/.cm_reconcile_jti');
        if (!is_dir($jtiDir)) {
            @mkdir($jtiDir, 0700, true);
        }
        if (!is_dir($jtiDir) || is_link($jtiDir)) {
            fwrite(STDERR, "FAIL-CLOSED: JTI replay store directory unavailable.\n");
            exit(2);
        }
        $jtiMarker = rtrim($jtiDir, '/') . '/' . hash('sha256', $jti) . '.used';
        $jtiFp = @fopen($jtiMarker, 'xb'); // Kernel-atomic O_CREAT|O_EXCL
        if ($jtiFp === false) {
            fwrite(STDERR, "FAIL-CLOSED: Operator token 'jti' replay detected.\n");
            exit(2);
        }
        fwrite($jtiFp, json_encode(['consumed_at' => gmdate('Y-m-d\TH:i:s\Z'), 'op_id' => $operationId, 'sub' => $actorId]) . "\n");
        fclose($jtiFp);
        @chmod($jtiMarker, 0600);
    }

    $res = CmOptionCSnapshotService::reconcile($db, $keyProvider, $snapshotDir, $operationId, $mode, $actorId, $correlationId);
    echo json_encode(['ok' => true, 'data' => $res], JSON_UNESCAPED_UNICODE) . "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $e->getMessage()]) . "\n");
    exit(1);
} finally {
    db_close($db);
}
