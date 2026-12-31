<?php
declare(strict_types=1);

namespace CmUi;

if (!\defined('IN_SIMPLERISK')) {
    \define('IN_SIMPLERISK', true);
}

require_once \realpath(__DIR__ . '/../../includes/functions.php');
require_once \realpath(__DIR__ . '/../../includes/authenticate.php');
require_once \realpath(__DIR__ . '/../../includes/alerts.php');
require_once \realpath(__DIR__ . '/../../includes/csrf.php');
require_once \realpath(__DIR__ . '/../../includes/rbac_unified.php');
require_once \realpath(__DIR__ . '/../../includes/rbac_scope.php');
require_once \realpath(__DIR__ . '/../../includes/renderutils.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmAuditService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmScopeService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmCatalogService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmImplementationService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmOceEngine.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmRiskMappingAndAdapterService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmLegacyControlReadOnlyGuard.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmLegacyControlService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmLegacyCutoverGuard.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmControlFamilyService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmCodeGeneratorService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmControlOwnershipService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmTraceabilityService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmLegacyMeasureMapService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmMeasureSourceService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmCanonicalJsonService.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmImportV2FeatureGate.php');
require_once \realpath(__DIR__ . '/../../includes/cm/CmHierarchyImportService.php');

function h(?string $s): string
{
    return \htmlspecialchars((string) $s, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
}

function initSession(bool $isApi = false): int
{
    if (\PHP_SAPI !== 'cli' && \session_status() === \PHP_SESSION_NONE) {
        if (\defined('USE_DATABASE_FOR_SESSIONS') && \USE_DATABASE_FOR_SESSIONS === 'true') {
            \session_set_save_handler('sess_open', 'sess_close', 'sess_read', 'sess_write', 'sess_destroy', 'sess_gc');
        }
        $secure = \function_exists('request_is_https')
            ? \request_is_https()
            : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        \session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        \session_name('SimpleRisk');
        \session_start();
    }

    if (\PHP_SAPI !== 'cli' && \function_exists('session_check')) {
        \session_check();
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    if ($isApi) {
        $secHeaders = \realpath(__DIR__ . '/../../includes/security_headers.php');
        if ($secHeaders && \is_file($secHeaders)) {
            require_once $secHeaders;
            if (\function_exists('apply_api_security_headers')) {
                \apply_api_security_headers();
            }
        }
    }
    return $uid;
}

function redirect(string $url): void
{
    while (\ob_get_level() > 0) {
        \ob_end_clean();
    }
    header('Location: ' . $url);
    exit;
}

function jsonOut(array $payload, int $status = 200): void
{
    while (\ob_get_level() > 0) {
        \ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function requirePagePermission(int $uid, string $permission): void
{
    if ($uid <= 0) {
        \set_alert(true, 'bad', 'Authentication required.');
        redirect('../index.php');
    }
    if (!\rbac_can($uid, $permission)) {
        \set_alert(true, 'bad', 'Permission denied (' . $permission . ').');
        redirect('../index.php');
    }
    $chkDb = \db_open();
    $hasScope = \Cm\CmScopeService::hasValidScope($chkDb, $uid);
    \db_close($chkDb);
    if (!$hasScope) {
        \set_alert(true, 'bad', 'Access denied: no valid RBAC scope assigned.');
        redirect('../index.php');
    }
}

function requirePostCsrf(): void
{
    $token = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!\validate_csrf_token($token)) {
        \set_alert(true, 'bad', 'Invalid CSRF token.');
        redirect($_SERVER['REQUEST_URI'] ?? 'index.php');
    }
}

function requireApiAccess(int $uid, string $permission): void
{
    if ($uid <= 0) {
        jsonOut(['ok' => false, 'error' => 'Authentication required'], 401);
    }
    if (!\rbac_can($uid, $permission)) {
        jsonOut(['ok' => false, 'error' => 'Permission denied (' . $permission . ')'], 403);
    }
    $chkDb = \db_open();
    $hasScope = \Cm\CmScopeService::hasValidScope($chkDb, $uid);
    \db_close($chkDb);
    if (!$hasScope) {
        jsonOut(['ok' => false, 'error' => 'Access denied: no valid RBAC scope assigned'], 403);
    }
}

function requireApiCsrf(): void
{
    $token = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!\validate_csrf_token($token)) {
        jsonOut(['ok' => false, 'error' => 'Invalid CSRF token'], 403);
    }
}

function csrfToken(): string
{
    if (\function_exists('generate_csrf_token')) {
        return (string) \generate_csrf_token();
    }
    return (string) ($_SESSION['csrf_token'] ?? '');
}

function renderTopNav(string $active, int $uid): void
{
    $tabs = [
        'catalog' => ['label' => 'Control Catalog & Measures', 'href' => 'index.php', 'perm' => 'cm.catalog.view'],
        'implementations' => ['label' => 'Implementations & Teams', 'href' => 'implementations.php', 'perm' => 'cm.catalog.view'],
        'assessments' => ['label' => 'OCE Assessments & Gate', 'href' => 'assessments.php', 'perm' => 'cm.catalog.view'],
        'risk_mappings' => ['label' => 'Risk-Control Mapping', 'href' => 'risk_mappings.php', 'perm' => 'cm.catalog.view'],
        'audit' => ['label' => 'Immutable Audit Log', 'href' => 'audit.php', 'perm' => 'cm.reports.cross_center'],
    ];
    echo '<style>
        .cm-wrap { padding: 16px 20px; }
        .cm-nav { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 16px; border-bottom: 2px solid #e2e8f0; padding-bottom: 10px; }
        .cm-nav a { padding: 7px 14px; border-radius: 6px; text-decoration: none; font-weight: 600; color: #334155; background: #f1f5f9; }
        .cm-nav a.active { background: #1e40af; color: #fff; }
        .cm-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px; margin-bottom: 16px; }
        .cm-badge { display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 12px; font-weight: 600; }
        .cm-badge-inh { background: #dbeafe; color: #1e40af; }
        .cm-badge-ovr { background: #ffedd5; color: #9a3412; }
        .cm-badge-ok { background: #dcfce7; color: #166534; }
        .cm-badge-warn { background: #fef9c3; color: #854d0e; }
        .cm-badge-err { background: #fee2e2; color: #991b1b; }
    </style>';
    echo '<div class="cm-wrap"><div class="cm-nav">';
    foreach ($tabs as $key => $t) {
        if (\rbac_can($uid, $t['perm'])) {
            $cls = $key === $active ? ' class="active"' : '';
            echo '<a href="' . h($t['href']) . '"' . $cls . '>' . h($t['label']) . '</a>';
        }
    }
    echo '</div>';
}
