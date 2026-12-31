<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// API scripts are direct entry points; guarded includes expect this constant.
if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

/**
 * Unified API Security Middleware
 * 
 * Provides comprehensive security for all API endpoints:
 * - Authentication (session-based)
 * - CSRF protection (POST requests)
 * - Security headers
 * - RBAC validation (optional)
 * 
 * Usage:
 * require_once(realpath(__DIR__ . '/api_secure_full.php'));
 * 
 * Optional RBAC check:
 * api_require_role('GLOBAL_ADMIN');
 */

// Apply security headers
require_once(realpath(__DIR__ . '/security_headers.php'));
apply_api_security_headers();

// Load authentication
require_once(realpath(__DIR__ . '/authenticate.php'));

/**
 * Resume the browser SimpleRisk session for standalone API entry points.
 * Admin pages call add_session_check(); API scripts must start the same session name/handler.
 */
function api_secure_bootstrap_session(): void
{
    if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_NONE) {
        return;
    }

    if (defined('USE_DATABASE_FOR_SESSIONS') && USE_DATABASE_FOR_SESSIONS === 'true') {
        session_set_save_handler('sess_open', 'sess_close', 'sess_read', 'sess_write', 'sess_destroy', 'sess_gc');
    }

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);

    sess_gc(1440);
    session_name('SimpleRisk');
    session_start();
    session_check();
}

api_secure_bootstrap_session();

// Load CSRF protection
require_once(realpath(__DIR__ . '/csrf.php'));

// Load RBAC functions
require_once(realpath(__DIR__ . '/rbac_scope.php'));
require_once(realpath(__DIR__ . '/rbac_authorization.php'));
require_once(realpath(__DIR__ . '/api_rbac_guards.php'));

// Load security monitoring if available
if (file_exists(__DIR__ . '/security_monitor.php')) {
    require_once(__DIR__ . '/security_monitor.php');
}

/**
 * Check if user is authenticated
 * 
 * @return bool True if authenticated
 */
function api_is_authenticated() {
    return isset($_SESSION['uid']) && !empty($_SESSION['uid']);
}

/**
 * Require authentication - exit if not authenticated
 * 
 * @return int User ID
 */
function api_require_auth() {
    if (!api_is_authenticated()) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Unauthorized',
            'message' => 'Authentication required'
        ]);
        exit;
    }
    return (int)$_SESSION['uid'];
}

/**
 * Validate CSRF token for POST requests
 * 
 * @return bool True if valid
 */
function api_validate_csrf() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!validate_csrf_token()) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'CSRF validation failed',
                'message' => 'Invalid or missing CSRF token'
            ]);
            exit;
        }
    }
    return true;
}

/**
 * Require specific role
 * 
 * @param string $role Role to check (e.g., 'GLOBAL_ADMIN')
 * @param int $user_id User ID (optional, defaults to current user)
 * @return bool True if user has role
 */
function api_require_role($role, $user_id = null) {
    if ($user_id === null) {
        $user_id = api_require_auth();
    }
    
    require_once realpath(__DIR__ . '/rbac_scope.php');
    $has_role = rbac_user_has_role_slug((int) $user_id, (string) $role);

    if (!$has_role) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'Forbidden',
            'message' => "Role '{$role}' required"
        ]);
        exit;
    }
    
    return true;
}

/**
 * Initialize API security (full protection)
 *
 * @param bool $require_csrf Whether to validate CSRF (default: true for POST)
 * @return int User ID
 */
function api_secure_init($require_csrf = true, ?string $rbac_permission = null) {
    $user_id = api_require_auth();

    if ($require_csrf) {
        api_validate_csrf();
    }

    if ($rbac_permission !== null && $rbac_permission !== '') {
        rbac_api_require_permission($rbac_permission);
    }

    // Security monitoring: Check for API abuse (temporarily disabled for debugging)
    /*
    if (function_exists('detect_api_abuse')) {
        $endpoint = $_SERVER['REQUEST_URI'] ?? 'unknown';
        if (detect_api_abuse($endpoint, $user_id)) {
            http_response_code(429);
            echo json_encode([
                'success' => false,
                'error' => 'Too Many Requests',
                'message' => 'API rate limit exceeded'
            ]);
            exit;
        }
    }
    */

    return $user_id;
}

// Auto-initialize if this file is included directly
if (basename($_SERVER['PHP_SELF']) === 'api_secure_full.php') {
    // This file should only be included, not accessed directly
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'Forbidden',
        'message' => 'This file should only be included, not accessed directly'
    ]);
    exit;
}
