<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

namespace Mvp;

/**
 * MVP bootstrap — loads shared core libraries and MVP services, initializes the
 * SimpleRisk session BEFORE any HTML output (so redirects and POST handlers
 * never hit "headers already sent"), and adapts depth-1 core templates for
 * /projects/mvp/.
 */

if (!\defined('IN_SIMPLERISK')) {
    \define('IN_SIMPLERISK', true);
}

require_once \realpath(__DIR__ . '/../../../includes/functions.php');
require_once \realpath(__DIR__ . '/../../../includes/authenticate.php');
require_once \realpath(__DIR__ . '/../../../includes/alerts.php');
require_once \realpath(__DIR__ . '/../../../includes/csrf.php');
require_once \realpath(__DIR__ . '/../../../includes/rbac_unified.php');
require_once \realpath(__DIR__ . '/../../../includes/project_security.php');
require_once \realpath(__DIR__ . '/../../../includes/project_risk.php');
require_once \realpath(__DIR__ . '/../../../includes/renderutils.php');

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/../services/MvpProjectControlAuditService.php';
require_once __DIR__ . '/../services/MvpProjectAccessService.php';
require_once __DIR__ . '/../services/MvpProjectRiskService.php';
require_once __DIR__ . '/../services/MvpProjectControlService.php';
require_once __DIR__ . '/../services/MvpProjectMeasureService.php';

/**
 * Initialize the SimpleRisk session without emitting HTML.
 * Must be called at the top of every MVP page and API endpoint.
 */
function initSession(bool $isApi = false): int
{
    if (\PHP_SAPI !== 'cli' && \session_status() === \PHP_SESSION_NONE) {
        if (\defined('USE_DATABASE_FOR_SESSIONS') && \USE_DATABASE_FOR_SESSIONS === 'true') {
            \session_set_save_handler('sess_open', 'sess_close', 'sess_read', 'sess_write', 'sess_destroy', 'sess_gc');
        }

        $secFetchDest = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '';
        $secFetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
        $embedded = ($secFetchDest === 'iframe') || ($secFetchSite === 'cross-site');
        $sameSite = $embedded ? 'None' : 'Strict';
        $secure = \function_exists('request_is_https')
            ? \request_is_https()
            : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

        \session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $sameSite,
        ]);

        \session_name('SimpleRisk');
        \session_start();
    }

    if (\PHP_SAPI !== 'cli' && \function_exists('session_check')) {
        \session_check();
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $GLOBALS['mvp_uid'] = $uid;

    if ($isApi) {
        require_once \realpath(__DIR__ . '/../../../includes/security_headers.php');
        if (\function_exists('apply_api_security_headers')) {
            \apply_api_security_headers();
        }
    }

    return $uid;
}

/**
 * Rewrite depth-1 relative links/assets emitted by shared templates (../css,
 * ../js, ../vendor, ../governance, etc.) so they resolve accurately from
 * /projects/mvp/ without modifying any core template file.
 */
function rewriteDepthOnePaths(string $html): string
{
    $rootTargets = 'css|js|vendor|images|fonts|favicon\.ico|admin|management|governance|compliance|assessments|assets|incidents|vulnerabilities|reports|projects|account|vrm|ai_classification|logout\.php|index\.php|reset\.php';
    return (string) \preg_replace(
        '#((?:href|src|action)\s*=\s*["\'])\.\./(' . $rootTargets . ')#i',
        '$1../../$2',
        $html
    );
}

/**
 * Render the shared SimpleRisk header/sidebar safely from depth-2 (/projects/mvp/)
 * and inject MVP stylesheet/script tags.
 */
function renderPageStart(array $scripts = ['selectize', 'datatables'], array $permissions = []): void
{
    \ob_start();
    \render_header_and_sidebar($scripts, $permissions);
    $html = (string) \ob_get_clean();
    $html = rewriteDepthOnePaths($html);

    $mvpAssets = '<link rel="stylesheet" href="assets/css/mvp.css?v=1">' . "\n"
        . '<script src="assets/js/mvp.js?v=1" defer></script>' . "\n";

    if (\stripos($html, '</head>') !== false) {
        $html = \preg_replace('/<\/head>/i', $mvpAssets . '</head>', $html, 1) ?? ($html . $mvpAssets);
    } else {
        $html = $mvpAssets . $html;
    }

    echo $html;
}

/**
 * Render the shared SimpleRisk footer safely from depth-2 (/projects/mvp/).
 */
function renderPageEnd(): void
{
    \ob_start();
    \render_footer();
    $html = (string) \ob_get_clean();
    echo rewriteDepthOnePaths($html);
}
