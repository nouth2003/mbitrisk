<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Secure Error Handling Library
 * 
 * Provides secure error handling to prevent sensitive data leakage
 * Logs detailed errors internally but returns generic messages to users
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

/**
 * Handle database error securely
 * 
 * @param Exception $e The exception
 * @param string $context Context for logging (e.g., "save_center")
 * @return array Error response array
 */
function handle_db_error($e, $context = 'database') {
    // Log detailed error for debugging
    error_log("[$context] Database Error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    
    // Return generic error to user
    return [
        'success' => false,
        'message' => 'A database error occurred. Please try again or contact support.'
    ];
}

/**
 * Handle general error securely
 * 
 * @param string $message Generic message for user
 * @param string $context Context for logging
 * @param string $details Detailed error for logging (optional)
 * @return array Error response array
 */
function handle_error($message, $context = 'error', $details = null) {
    // Log detailed error if provided
    if ($details !== null) {
        error_log("[$context] Error: $details");
    } else {
        error_log("[$context] Error occurred");
    }
    
    // Return generic error to user
    return [
        'success' => false,
        'message' => $message
    ];
}

/**
 * Send JSON error response
 * 
 * @param string $message Generic message for user
 * @param int $code HTTP status code
 * @param string $context Context for logging
 * @param string $details Detailed error for logging (optional)
 */
function send_json_error($message, $code = 500, $context = 'error', $details = null) {
    http_response_code($code);
    
    // Log detailed error
    if ($details !== null) {
        error_log("[$context] Error: $details");
    } else {
        error_log("[$context] Error: $message");
    }
    
    // Send generic error to user
    echo json_encode([
        'success' => false,
        'message' => $message
    ]);
    exit;
}

/**
 * Set custom error handler for production
 */
function set_secure_error_handler() {
    set_error_handler(function($errno, $errstr, $errfile, $errline) {
        // Log error details
        error_log("Error [$errno]: $errstr in $errfile on line $errline");
        
        // Don't display to user in production
        if (error_reporting() === 0) {
            return false;
        }
        
        // Return generic message
        return true;
    });
    
    set_exception_handler(function($exception) {
        // Log exception details
        error_log("Uncaught Exception: " . $exception->getMessage() . " in " . $exception->getFile() . ":" . $exception->getLine());
        
        // Return generic error
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'An internal error occurred. Please try again.'
        ]);
    });
}
