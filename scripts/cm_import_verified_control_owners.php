<?php
declare(strict_types=1);

/**
 * R1-H Stage 3 (DEC-02A Option D): Business-Signed Security Control Ownership Importer.
 *
 * Usage:
 *   php scripts/cm_import_verified_control_owners.php --file=/path/to/signed_mapping.json --actor=1 [--commit]
 *
 * Defaults to DRY-RUN (zero DB writes). Requires non-empty approved_by, approval_date, approval_signature.
 * Never infers Team ownership from owner_user_id, Center, or Team Leader.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$opts = getopt('', ['file:', 'actor:', 'commit', 'db-host::', 'db-port::', 'db-name::', 'db-user::', 'db-pass::']);
$file = (string) ($opts['file'] ?? '');
$actor = (int) ($opts['actor'] ?? 0);
$commit = array_key_exists('commit', $opts);

if ($file === '' || !is_file($file) || $actor <= 0) {
    fwrite(STDERR, "Usage: php scripts/cm_import_verified_control_owners.php --file=<json> --actor=<user_id> [--commit]\n");
    exit(2);
}

require_once __DIR__ . '/../includes/cm/CmAuditService.php';
require_once __DIR__ . '/../includes/cm/CmControlOwnershipService.php';

$manifest = json_decode((string) file_get_contents($file), true);
if (!is_array($manifest)) {
    fwrite(STDERR, "ERROR: Failed to parse JSON manifest: {$file}\n");
    exit(3);
}

$host = (string) ($opts['db-host'] ?? getenv('DB_HOST') ?: 'mbrisk-db');
$port = (string) ($opts['db-port'] ?? getenv('DB_PORT') ?: '3306');
$name = (string) ($opts['db-name'] ?? getenv('DB_NAME') ?: '');
$user = (string) ($opts['db-user'] ?? getenv('DB_USER') ?: 'root');
$pass = (string) ($opts['db-pass'] ?? getenv('DB_PASS') ?: '');

if ($name === '') {
    fwrite(STDERR, "ERROR: Specify --db-name (e.g. mbrisk_test123).\n");
    exit(2);
}

$pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

try {
    $res = \Cm\CmControlOwnershipService::importVerifiedMappings($pdo, $manifest, $actor, !$commit);
    echo json_encode(['ok' => true, 'database' => $name, 'result' => $res], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(4);
}
