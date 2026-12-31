#!/usr/bin/env php
<?php

/**
 * RBAC permission coverage scanner — APIs and sensitive handlers.
 *
 * Usage (from code-mbrisk root):
 *   php scripts/rbac_permission_coverage.php
 *   php scripts/rbac_permission_coverage.php --md > ../RBAC_PERMISSION_COVERAGE.md
 *   php scripts/rbac_permission_coverage.php --json
 *
 * Exit: 0 if no unprotected mutating endpoints, 1 otherwise.
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
$writeMd = in_array('--md', $argv ?? [], true);
$asJson = in_array('--json', $argv ?? [], true);
$verbose = in_array('--verbose', $argv ?? [], true);

$scanDirs = [
    $root . '/api',
    $root . '/includes',
    $root . '/vrm/api',
    $root . '/admin',
];

$skipPathParts = ['/vendor/', '/backups/', '/documentation/', '/node_modules/'];

/** Terminating RBAC gates (403/exit). */
const TERMINATING_PATTERNS = [
    'api_rbac_require(' => 'api_rbac_require',
    'api_rbac_require_any(' => 'api_rbac_require_any',
    'api_guard_' => 'api_guard_*',
    'api_v2_check_admin(' => 'api_v2_check_admin',
    'api_v2_check_permission(' => 'api_v2_check_permission',
    'upgrade_session_is_system_admin(' => 'upgrade_session_is_system_admin',
    'upgrade_user_is_system_admin(' => 'upgrade_user_is_system_admin',
    'rbac_authorize(' => 'rbac_authorize',
    'rbac_api_require_' => 'rbac_api_require_*',
    'rbac_api_require_system_admin' => 'rbac_api_require_system_admin',
    'rbac_api_require_manage' => 'rbac_api_require_manage',
    'enforce_permission(' => 'enforce_permission',
    'vrm_require_' => 'vrm_require_*',
    'vrm_rbac_deny' => 'vrm_rbac_deny',
    'rbac_page_require_' => 'rbac_page_require_*',
    'api_rbac_forbidden(' => 'api_rbac_forbidden',
];

/** Legacy / transitional fallback (is_admin session bit, not rbac_can). */
const FALLBACK_PATTERNS = [
    'is_admin(' => 'is_admin',
    'vrm_user_is_admin(' => 'vrm_user_is_admin',
    '$_SESSION[\'admin\']' => '$_SESSION[admin]',
    '$_SESSION["admin"]' => '$_SESSION[admin]',
];

/** Non-terminating (branching only — weak for mutating). */
const SOFT_PATTERNS = [
    'api_rbac_can(' => 'api_rbac_can',
    'rbac_can(' => 'rbac_can',
    'rbac_has_permission(' => 'rbac_has_permission',
    'check_permission(' => 'check_permission',
    'has_permission(' => 'has_permission',
    'api_rbac_is_system_admin' => 'api_rbac_is_system_admin',
];

const AUTH_ONLY_PATTERNS = [
    'api_secure_init(' => 'api_secure_init',
    'api_guard_authenticated(' => 'api_guard_authenticated',
    'is_session_authenticated(' => 'is_session_authenticated',
    'add_session_check(' => 'add_session_check',
    'require_admin.php' => 'require_admin',
];

/** Loaded guards that terminate before handler logic. */
const INCLUDE_GUARD_PATTERNS = [
    '_require_admin_api.php' => '_require_admin_api',
    'api_secure_full.php' => 'api_secure_full',
    'vrm_api_bootstrap.php' => 'vrm_api_bootstrap',
];

/**
 * @return list<array{route:string,method:string,handler:string,source:string,line:int}>
 */
function parse_route_file(string $path): array
{
    $content = file_get_contents($path);
    if ($content === false) {
        return [];
    }
    $routes = [];
    $re = '/app\(\)->(get|post|put|delete|patch)\s*\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)/i';
    if (preg_match_all($re, $content, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[1] as $i => $methodMatch) {
            $offset = $m[0][$i][1];
            $lineStart = strrpos(substr($content, 0, $offset), "\n");
            $linePrefix = $lineStart === false ? substr($content, 0, $offset) : substr($content, $lineStart, $offset - $lineStart);
            if (preg_match('/^\s*\/\//', $linePrefix)) {
                continue;
            }
            $method = strtoupper($methodMatch[0]);
            $route = $m[2][$i][0];
            $handler = $m[3][$i][0];
            $line = substr_count(substr($content, 0, $offset), "\n") + 1;
            $routes[] = [
                'route' => $route,
                'method' => $method,
                'handler' => $handler,
                'source' => $path,
                'line' => $line,
            ];
        }
    }

    return $routes;
}

/**
 * @return array<string, array{file:string, body:string}>
 */
function build_function_index(array $phpFiles): array
{
    $index = [];
    foreach ($phpFiles as $file) {
        $content = file_get_contents($file);
        if ($content === false) {
            continue;
        }
        if (!preg_match_all('/\bfunction\s+([a-zA-Z0-9_]+)\s*\(/', $content, $m, PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($m[1] as $i => $nameMatch) {
            $name = $nameMatch[0];
            $start = $m[0][$i][1];
            $nextStart = isset($m[0][$i + 1]) ? $m[0][$i + 1][1] : strlen($content);
            $chunk = substr($content, $start, min(12000, $nextStart - $start));
            if (!isset($index[$name]) || strlen($chunk) > strlen($index[$name]['body'])) {
                $index[$name] = ['file' => $file, 'body' => $chunk];
            }
        }
    }

    return $index;
}

/**
 * @return array{terminating:list<string>,fallback:list<string>,soft:list<string>,auth:list<string>}
 */
function analyze_code(string $code): array
{
    $terminating = [];
    $fallback = [];
    $soft = [];
    $auth = [];

    foreach (TERMINATING_PATTERNS as $needle => $label) {
        if (str_contains($code, $needle)) {
            $terminating[] = $label;
        }
    }
    foreach (FALLBACK_PATTERNS as $needle => $label) {
        if (str_contains($code, $needle)) {
            $fallback[] = $label;
        }
    }
    foreach (SOFT_PATTERNS as $needle => $label) {
        if (str_contains($code, $needle)) {
            $soft[] = $label;
        }
    }
    foreach (AUTH_ONLY_PATTERNS as $needle => $label) {
        if (str_contains($code, $needle)) {
            $auth[] = $label;
        }
    }
    foreach (INCLUDE_GUARD_PATTERNS as $needle => $label) {
        if (str_contains($code, $needle)) {
            $terminating[] = $label;
        }
    }

    return [
        'terminating' => array_values(array_unique($terminating)),
        'fallback' => array_values(array_unique($fallback)),
        'soft' => array_values(array_unique($soft)),
        'auth' => array_values(array_unique($auth)),
    ];
}

function is_mutating_route(string $method, string $route, string $handler, string $code): bool
{
    if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
        return true;
    }
    if (preg_match('/\b(add|update|delete|save|create|remove|import|approve|reopen|mitigation|assign)\b/i', $route)) {
        return true;
    }
    if (preg_match('/^(add|update|delete|save|create|remove|import|approve)/i', $handler)) {
        return true;
    }
    if (preg_match('/\$_POST\b|\$_REQUEST\b|get_param\s*\(\s*[\'"]POST/i', substr($code, 0, 2000))) {
        return true;
    }

    return false;
}

function suggest_permission(string $method, string $route, string $handler): string
{
    $r = strtolower($route);
    $h = strtolower($handler);

    if (str_contains($r, 'role_responsibilit') || str_contains($h, 'responsibilit')) {
        return 'admin.roles';
    }
    if (str_contains($r, '/admin') || str_contains($h, 'admin') || str_contains($h, 'center')) {
        return 'system_admin';
    }
    if (str_contains($r, 'sod') || str_contains($h, 'sod')) {
        return 'admin.permissions';
    }
    if (str_contains($r, 'assignment') || str_contains($h, 'assignment')) {
        return 'admin.users';
    }
    if (str_contains($r, 'import_risk') || str_contains($h, 'import_risk')) {
        return 'system_admin';
    }
    if (preg_match('#/management/risk/(add|save)#', $r) || str_contains($h, 'addrisk')) {
        return 'submit_risks';
    }
    if (preg_match('#/management/risk/(update|save|close|mitigation|review|accept)#', $r)) {
        return 'modify_risks / updaterisks';
    }
    if (str_contains($r, 'management/risk') || str_contains($h, 'risk')) {
        return 'riskmanagement + scope (viewrisks/updaterisks)';
    }
    if (str_contains($r, 'governance') || str_contains($h, 'governance') || str_contains($h, 'framework') || str_contains($h, 'control')) {
        return 'governance';
    }
    if (str_contains($r, 'compliance') || str_contains($h, 'audit') || str_contains($h, 'test')) {
        return 'compliance';
    }
    if (str_contains($r, 'assessment') || str_contains($r, 'vrm') || str_contains($h, 'vrm')) {
        return 'vrm.assessment.* (by action)';
    }
    if (str_contains($r, 'asset') || str_contains($h, 'asset')) {
        return 'asset';
    }
    if (str_contains($r, 'report') || str_contains($h, 'report') || str_contains($h, 'dynamic')) {
        return 'riskmanagement / reporting.view';
    }
    if (str_contains($r, 'project') || str_contains($h, 'project')) {
        return 'manage_projects';
    }
    if (str_contains($r, 'exception') || str_contains($h, 'exception')) {
        return 'governance / create_exception|update_exception';
    }
    if (str_contains($h, 'impact') || str_contains($h, 'likelihood')) {
        return 'system_admin';
    }
    if ($method === 'GET') {
        return 'riskmanagement or module-specific .view';
    }

    return 'system_admin (review manually)';
}

/**
 * @param array<string, mixed> $entry
 * @return string compliant|fallback|unprotected|weak|info
 */
function classify_endpoint(array $entry): string
{
    $mutating = $entry['mutating'];
    $t = $entry['checks']['terminating'];
    $f = $entry['checks']['fallback'];
    $s = $entry['checks']['soft'];
    $a = $entry['checks']['auth'];

    if ($t !== []) {
        return $f !== [] ? 'fallback' : 'compliant';
    }

    // Standalone scripts that only include a guard file (e.g. _require_admin_api).
    if ($entry['type'] === 'standalone' && $a !== [] && preg_match('/_require_admin|api_secure_full/', implode(' ', $a))) {
        return 'compliant';
    }

    if ($f !== []) {
        return 'fallback';
    }

    if ($mutating) {
        if ($s !== []) {
            return 'weak';
        }

        return 'unprotected';
    }

    if ($s !== [] || $a !== []) {
        return 'info';
    }

    return 'unprotected';
}

// Collect PHP files
$phpFiles = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    $skip = false;
    foreach ($skipPathParts as $part) {
        if (str_contains($path, $part)) {
            $skip = true;
            break;
        }
    }
    if ($skip) {
        continue;
    }
    $phpFiles[] = $path;
}

$functionIndex = build_function_index($phpFiles);

$endpoints = [];

// Routed APIs
foreach ([$root . '/api/index.php', $root . '/api/v2/index.php'] as $routeFile) {
    if (!is_file($routeFile)) {
        continue;
    }
    $apiVersion = str_contains($routeFile, '/v2/') ? 'v2' : 'v1';
    foreach (parse_route_file($routeFile) as $r) {
        $handler = $r['handler'];
        $code = '';
        $handlerFile = '';
        if (isset($functionIndex[$handler])) {
            $handlerFile = $functionIndex[$handler]['file'];
            $code = $functionIndex[$handler]['body'];
        }
        $checks = analyze_code($code);
        $relHandler = $handlerFile !== '' ? str_replace($root . '/', '', $handlerFile) : '(not found)';
        $endpoints[] = [
            'id' => '[' . $apiVersion . '] ' . $r['method'] . ' ' . $r['route'],
            'type' => 'route',
            'method' => $r['method'],
            'route' => $r['route'],
            'handler' => $handler,
            'file' => $relHandler,
            'route_file' => str_replace($root . '/', '', $routeFile),
            'line' => $r['line'],
            'mutating' => is_mutating_route($r['method'], $r['route'], $handler, $code),
            'checks' => $checks,
            'suggested_permission' => suggest_permission($r['method'], $r['route'], $handler),
        ];
        $endpoints[count($endpoints) - 1]['status'] = classify_endpoint($endpoints[count($endpoints) - 1]);
    }
}

// Standalone api/*.php scripts
foreach (glob($root . '/api/*.php') ?: [] as $apiFile) {
    $base = basename($apiFile);
    if (in_array($base, ['index.php'], true) || str_starts_with($base, '_')) {
        continue;
    }
    $code = (string) file_get_contents($apiFile);
    $checks = analyze_code($code);
    $method = 'SCRIPT';
    if (preg_match('/\$_SERVER\[[\'"]REQUEST_METHOD[\'"]\]\s*===\s*[\'"]POST/i', $code)
        || preg_match('/\$_POST\b/', $code)) {
        $method = 'POST';
    }
    $mutating = is_mutating_route($method, $base, $base, $code);
    $endpoints[] = [
        'id' => 'SCRIPT /api/' . $base,
        'type' => 'standalone',
        'method' => $method,
        'route' => '/api/' . $base,
        'handler' => $base,
        'file' => 'api/' . $base,
        'route_file' => 'api/' . $base,
        'line' => 1,
        'mutating' => $mutating,
        'checks' => $checks,
        'suggested_permission' => suggest_permission($method, $base, $base),
    ];
    $endpoints[count($endpoints) - 1]['status'] = classify_endpoint($endpoints[count($endpoints) - 1]);
}

// VRM API scripts
foreach (glob($root . '/vrm/api/*.php') ?: [] as $vrmFile) {
    $base = basename($vrmFile);
    $code = (string) file_get_contents($vrmFile);
    $checks = analyze_code($code);
    $method = str_contains($code, '$_POST') || str_contains($code, 'POST') ? 'POST' : 'GET';
    $mutating = is_mutating_route($method, 'vrm/' . $base, $base, $code);
    $endpoints[] = [
        'id' => 'VRM /vrm/api/' . $base,
        'type' => 'vrm',
        'method' => $method,
        'route' => '/vrm/api/' . $base,
        'handler' => $base,
        'file' => 'vrm/api/' . $base,
        'route_file' => 'vrm/api/' . $base,
        'line' => 1,
        'mutating' => $mutating,
        'checks' => $checks,
        'suggested_permission' => suggest_permission($method, 'vrm/' . $base, $base),
    ];
    $endpoints[count($endpoints) - 1]['status'] = classify_endpoint($endpoints[count($endpoints) - 1]);
}

// Admin POST actions (sensitive UI)
foreach (glob($root . '/admin/*.php') ?: [] as $adminFile) {
    $code = (string) file_get_contents($adminFile);
    if (!preg_match('/\$_POST\b|isset\s*\(\s*\$_POST/', $code)) {
        continue;
    }
    $checks = analyze_code($code);
    if (str_contains($code, 'require_admin.php') || str_contains($code, 'check_admin')) {
        $checks['auth'][] = 'require_admin.php';
    }
    $rel = str_replace($root . '/', '', $adminFile);
    $endpoints[] = [
        'id' => 'ADMIN POST ' . $rel,
        'type' => 'admin_ui',
        'method' => 'POST',
        'route' => '/' . $rel,
        'handler' => basename($adminFile),
        'file' => $rel,
        'route_file' => $rel,
        'line' => 0,
        'mutating' => true,
        'checks' => $checks,
        'suggested_permission' => suggest_permission('POST', $rel, basename($adminFile)),
    ];
    $entry = &$endpoints[count($endpoints) - 1];
    if ($entry['checks']['terminating'] !== [] || in_array('require_admin.php', $entry['checks']['auth'], true)) {
        $entry['status'] = $entry['checks']['fallback'] !== [] ? 'fallback' : 'compliant';
    } else {
        $entry['status'] = classify_endpoint($entry);
    }
    unset($entry);
}

// Bucket results
$unprotected = [];
$fallback = [];
$compliant = [];
$weak = [];
$info = [];

foreach ($endpoints as $ep) {
    switch ($ep['status']) {
        case 'unprotected':
            $unprotected[] = $ep;
            break;
        case 'fallback':
            $fallback[] = $ep;
            break;
        case 'compliant':
            $compliant[] = $ep;
            break;
        case 'weak':
            $weak[] = $ep;
            break;
        default:
            $info[] = $ep;
    }
}

// Sort for stable output
$sortFn = static fn(array $a, array $b): int => strcmp($a['id'], $b['id']);
usort($unprotected, $sortFn);
usort($fallback, $sortFn);
usort($compliant, $sortFn);
usort($weak, $sortFn);

$report = [
    'generated_at' => date('c'),
    'scanned_root' => $root,
    'summary' => [
        'total_endpoints' => count($endpoints),
        'compliant' => count($compliant),
        'fallback' => count($fallback),
        'unprotected_mutating' => count(array_filter($unprotected, static fn($e) => $e['mutating'])),
        'unprotected_all' => count($unprotected),
        'weak' => count($weak),
        'info_readonly' => count($info),
    ],
    'unprotected' => $unprotected,
    'weak' => $weak,
    'fallback' => $fallback,
    'compliant' => $compliant,
];

if ($asJson) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit($report['summary']['unprotected_mutating'] > 0 ? 1 : 0);
}

function format_endpoint_row(array $ep): string
{
    $gates = array_merge(
        $ep['checks']['terminating'],
        $ep['checks']['soft'],
        $ep['checks']['auth']
    );
    $fb = $ep['checks']['fallback'] !== [] ? implode(', ', $ep['checks']['fallback']) : '—';
    $gateStr = $gates !== [] ? implode(', ', $gates) : '—';
    $mut = $ep['mutating'] ? 'yes' : 'no';

    return sprintf(
        "| `%s` | %s | `%s` | %s | %s | %s | `%s` |",
        $ep['id'],
        $ep['method'],
        $ep['handler'],
        $mut,
        $gateStr,
        $fb,
        $ep['suggested_permission']
    );
}

if ($writeMd) {
    $md = "# RBAC Permission Coverage\n\n";
    $md .= "**Generated:** " . $report['generated_at'] . "  \n";
    $md .= "**Scanner:** `code-mbrisk/scripts/rbac_permission_coverage.php`\n\n";
    $md .= "## Summary\n\n";
    $md .= "| Metric | Count |\n|--------|------:|\n";
    foreach ($report['summary'] as $k => $v) {
        $md .= '| ' . str_replace('_', ' ', ucfirst($k)) . ' | ' . $v . " |\n";
    }
    $md .= "\n**Legend:** *Compliant* = terminating gate (`api_rbac_require`, `api_guard_*`, `api_v2_check_permission`, …). ";
    $md .= "*Fallback* = uses `rbac_can_or_legacy_admin` / `is_admin` / session admin. ";
    $md .= "*Unprotected* = mutating handler with no terminating gate detected.\n\n";

    $unprotectedMutating = array_values(array_filter($unprotected, static fn(array $e): bool => $e['mutating']));
    $unprotectedReadonly = array_values(array_filter($unprotected, static fn(array $e): bool => !$e['mutating']));

    $md .= "## Unprotected APIs (mutating)\n\n";
    $md .= "POST/PUT/DELETE (or equivalent) handlers with **no terminating** RBAC gate detected.\n\n";
    if ($unprotectedMutating === [] && $weak === []) {
        $md .= "_None detected._\n\n";
    } else {
        $md .= "| Endpoint | Method | Handler | Gates found | Fallback | Suggested permission |\n";
        $md .= "|----------|--------|---------|-------------|----------|----------------------|\n";
        foreach (array_merge($unprotectedMutating, $weak) as $ep) {
            $gates = array_merge($ep['checks']['terminating'], $ep['checks']['soft'], $ep['checks']['auth']);
            $fb = $ep['checks']['fallback'] !== [] ? implode(', ', $ep['checks']['fallback']) : '—';
            $gateStr = $gates !== [] ? implode(', ', $gates) : '—';
            $md .= sprintf(
                "| `%s` | %s | `%s` | %s | %s | `%s` |\n",
                $ep['id'],
                $ep['method'],
                $ep['handler'],
                $gateStr,
                $fb,
                $ep['suggested_permission']
            );
        }
        $md .= "\n";
    }

    $md .= "### Weak protection (non-terminating gate on mutating routes)\n\n";
    $md .= "Uses `api_rbac_can()` / `check_permission()` only — should migrate to `api_rbac_require()` or `api_guard_*`.\n\n";
    if ($weak === []) {
        $md .= "_Listed above if any; otherwise none._\n\n";
    }

    $md .= "### Read-only routes without RBAC gate (informational)\n\n";
    if ($unprotectedReadonly === []) {
        $md .= "_None._\n\n";
    } else {
        $md .= "First 30 of " . count($unprotectedReadonly) . " — often HTML form loaders; verify parent page gates.\n\n";
        $md .= "| Endpoint | Handler | Suggested permission |\n|----------|---------|----------------------|\n";
        foreach (array_slice($unprotectedReadonly, 0, 30) as $ep) {
            $md .= sprintf("| `%s` | `%s` | `%s` |\n", $ep['id'], $ep['handler'], $ep['suggested_permission']);
        }
        $md .= "\n";
    }

    $md .= "## APIs using fallback\n\n";
    $md .= "Terminating gate present but **also** legacy fallback (`rbac_can_or_legacy_admin`, `is_admin`, …), ";
    $md .= "or fallback without terminating gate.\n\n";
    if ($fallback === []) {
        $md .= "_None detected._\n\n";
    } else {
        $md .= "| Endpoint | Method | Handler | Mutating | Gates | Fallback used | Suggested permission |\n";
        $md .= "|----------|--------|---------|----------|-------|---------------|----------------------|\n";
        foreach ($fallback as $ep) {
            $md .= format_endpoint_row($ep) . "\n";
        }
        $md .= "\n";
    }

    $md .= "## Fully compliant APIs\n\n";
    $md .= "Sample (first 40). Run `php scripts/rbac_permission_coverage.php --json` for full list.\n\n";
    if ($compliant === []) {
        $md .= "_None classified as fully compliant without fallback._\n\n";
    } else {
        $md .= "| Endpoint | Method | Handler | Mutating | Gates | Fallback | Suggested permission |\n";
        $md .= "|----------|--------|---------|----------|-------|----------|----------------------|\n";
        foreach (array_slice($compliant, 0, 40) as $ep) {
            $md .= format_endpoint_row($ep) . "\n";
        }
        if (count($compliant) > 40) {
            $md .= "\n_… and " . (count($compliant) - 40) . " more compliant endpoints._\n";
        }
        $md .= "\n";
    }

    $md .= "## Notes\n\n";
    $md .= "- Routed handlers resolved via `function` index across `includes/`, `api/v2/includes/`, etc.\n";
    $md .= "- `api_rbac_can()` alone on **POST/DELETE** routes is classified as **weak** (non-terminating).\n";
    $md .= "- `whoami` and read-only GET routes may appear as *info* if only session-authenticated.\n";
    $md .= "- Re-run after changes: `php scripts/rbac_permission_coverage.php --md > ../RBAC_PERMISSION_COVERAGE.md`\n";

    echo $md;
    exit($report['summary']['unprotected_mutating'] > 0 ? 1 : 0);
}

// CLI summary
echo "RBAC Permission Coverage\n";
echo str_repeat('=', 40) . "\n";
foreach ($report['summary'] as $k => $v) {
    echo str_pad($k . ':', 28) . $v . "\n";
}
echo "\nUnprotected (mutating): " . $report['summary']['unprotected_mutating'] . "\n";
if ($verbose && $unprotected !== []) {
    echo "\nTop unprotected:\n";
    foreach (array_slice($unprotected, 0, 25) as $ep) {
        echo "  - {$ep['id']} -> {$ep['file']} (suggest: {$ep['suggested_permission']})\n";
    }
}
echo "\nRun with --md to write markdown report.\n";

exit($report['summary']['unprotected_mutating'] > 0 ? 1 : 0);
