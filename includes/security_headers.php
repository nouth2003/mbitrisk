<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Security Headers Library
 * 
 * Provides security HTTP headers to protect against common web vulnerabilities
 * Includes CSP, XSS protection, clickjacking protection, and more
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

/**
 * Apply security headers
 * 
 * @param bool $https Whether the site is using HTTPS (default: auto-detect)
 */
function apply_security_headers($https = null) {
    // Auto-detect HTTPS if not specified
    if ($https === null) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
                 ($_SERVER['SERVER_PORT'] == 443) ||
                 (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    }
    
    // X-Frame-Options: Prevent clickjacking
    header('X-Frame-Options: SAMEORIGIN');
    
    // X-Content-Type-Options: Prevent MIME sniffing
    header('X-Content-Type-Options: nosniff');
    
    // X-XSS-Protection: Enable XSS filter
    header('X-XSS-Protection: 1; mode=block');
    
    // Referrer-Policy: Control referrer information
    header('Referrer-Policy: strict-origin-when-cross-origin');
    
    // Permissions-Policy: Restrict browser features
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    
    // Content-Security-Policy: Strict nonce-based CSP for bank-grade security
    // No unsafe-inline fallback - scripts must use nonce attribute
    $csp_nonce = isset($GLOBALS['csp_nonce']) ? "'nonce-{$GLOBALS['csp_nonce']}'" : "'none'";

    $csp = "default-src 'self'; " .
           "script-src 'self' {$csp_nonce} https://cdn.jsdelivr.net https://code.jquery.com https://cdnjs.cloudflare.com; " .
           "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com; " .
           "img-src 'self' data: https:; " .
           "font-src 'self' data: https://cdn.jsdelivr.net https://cdnjs.cloudflare.com; " .
           "connect-src 'self'; " .
           "frame-src 'self'; " .
           "object-src 'none'; " .
           "base-uri 'self'; " .
           "form-action 'self'; " .
           "require-trusted-types-for 'script'; " .
           "script-src-attr 'none';";
    
    header("Content-Security-Policy: {$csp}");
    
    // Strict-Transport-Security: Only if HTTPS is enabled
    if ($https) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
    }
}

/**
 * Apply API-specific security headers (more permissive for API endpoints)
 */
function apply_api_security_headers() {
    // X-Frame-Options: Prevent clickjacking
    header('X-Frame-Options: DENY');
    
    // X-Content-Type-Options: Prevent MIME sniffing
    header('X-Content-Type-Options: nosniff');
    
    // X-XSS-Protection: Enable XSS filter
    header('X-XSS-Protection: 1; mode=block');
    
    // Referrer-Policy: Control referrer information
    header('Referrer-Policy: no-referrer');
    
    // Permissions-Policy: Restrict browser features
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    
    // Content-Security-Policy: API endpoints don't need most resources
    $csp = "default-src 'none'; " .
           "script-src 'none'; " .
           "style-src 'none'; " .
           "img-src 'none'; " .
           "font-src 'none'; " .
           "connect-src 'self';";
    
    header("Content-Security-Policy: {$csp}");
}
