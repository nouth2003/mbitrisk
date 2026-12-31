<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * CSRF Protection Library
 * 
 * Provides token generation and validation for CSRF protection
 * Supports both form-based and header-based (AJAX) token submission
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

/**
 * Generate CSRF token
 * 
 * @return string CSRF token
 */
function generate_csrf_token() {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    
    // Generate token if not exists
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['csrf_token_time'] = time();
    }
    
    // Regenerate token if older than 1 hour
    if (isset($_SESSION['csrf_token_time']) && (time() - $_SESSION['csrf_token_time']) > 3600) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['csrf_token_time'] = time();
    }
    
    return $_SESSION['csrf_token'];
}

/**
 * Validate CSRF token
 * 
 * @param string $token Token to validate
 * @return bool True if valid, false otherwise
 */
function validate_csrf_token($token = null) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    
    // Get token from parameter, header, or POST
    if ($token === null) {
        $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    }

    $token = is_string($token) ? $token : '';

    // Accept app csrf_token and VRM-aligned vrm_csrf_token (pages sync both; they can diverge).
    $candidates = [];
    if (isset($_SESSION['csrf_token']) && is_string($_SESSION['csrf_token']) && $_SESSION['csrf_token'] !== '') {
        $candidates[] = $_SESSION['csrf_token'];
    }
    if (isset($_SESSION['vrm_csrf_token']) && is_string($_SESSION['vrm_csrf_token']) && $_SESSION['vrm_csrf_token'] !== '') {
        $candidates[] = $_SESSION['vrm_csrf_token'];
    }

    if ($token !== '' && $candidates !== []) {
        foreach ($candidates as $session_token) {
            if (hash_equals($session_token, $token)) {
                // Check token age (max 1 hour) when timestamp is present.
                if (isset($_SESSION['csrf_token_time']) && (time() - (int) $_SESSION['csrf_token_time']) > 3600) {
                    return false;
                }

                return true;
            }
        }
    }

    // csrf-magic.js injects __csrf_magic on jQuery.ajax POSTs (VRM assignment UI).
    $csrf_magic_name = $GLOBALS['csrf']['input-name'] ?? '__csrf_magic';
    if (!empty($_POST[$csrf_magic_name]) && function_exists('csrf_check')) {
        return csrf_check(false);
    }

    return false;
}

/**
 * Get CSRF token for use in forms
 * 
 * @return string CSRF token
 */
function get_csrf_token() {
    return generate_csrf_token();
}

/**
 * Generate CSRF token HTML input
 * 
 * @return string HTML input element
 */
function csrf_token_field() {
    $token = generate_csrf_token();
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token) . '">';
}
