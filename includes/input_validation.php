<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Input Validation Library
 * 
 * Provides input validation functions to prevent injection attacks
 * Includes length validation, whitelist validation, and sanitization
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

/**
 * Validate string length
 * 
 * @param string $input Input string
 * @param int $min Minimum length (0 for no minimum)
 * @param int $max Maximum length
 * @return bool True if valid
 */
function validate_length($input, $max, $min = 0) {
    $length = strlen($input);
    return $length >= $min && $length <= $max;
}

/**
 * Validate against whitelist
 * 
 * @param string $input Input string
 * @param array $allowed_values Array of allowed values
 * @return bool True if valid
 */
function validate_whitelist($input, $allowed_values) {
    return in_array($input, $allowed_values, true);
}

/**
 * Validate email format
 * 
 * @param string $email Email address
 * @return bool True if valid
 */
function validate_email($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Validate integer in range
 * 
 * @param mixed $input Input value
 * @param int $min Minimum value
 * @param int $max Maximum value
 * @return bool True if valid
 */
function validate_int_range($input, $min = PHP_INT_MIN, $max = PHP_INT_MAX) {
    if (!is_numeric($input)) {
        return false;
    }
    $int = (int)$input;
    return $int >= $min && $int <= $max;
}

/**
 * Sanitize string output
 * 
 * @param string $input Input string
 * @param int $max_length Maximum length to return
 * @return string Sanitized string
 */
function sanitize_string($input, $max_length = 1000) {
    $input = trim($input);
    if (strlen($input) > $max_length) {
        $input = substr($input, 0, $max_length);
    }
    return $input;
}

/**
 * Validate risk status
 * 
 * @param string $status Risk status
 * @return bool True if valid
 */
function validate_risk_status($status) {
    $valid_statuses = ['Open', 'Closed', 'Mitigated', 'Risk Accepted', 'In Progress'];
    return validate_whitelist($status, $valid_statuses);
}

/**
 * Validate role
 * 
 * @param string $role Role name
 * @return bool True if valid
 */
function validate_role($role) {
    $valid_roles = ['GLOBAL_ADMIN', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'COORDINATOR', 'RISK_COORDINATOR', 'VIEWER'];
    return validate_whitelist($role, $valid_roles);
}

/**
 * Validate scope type
 * 
 * @param string $scope_type Scope type
 * @return bool True if valid
 */
function validate_scope_type($scope_type) {
    $valid_scopes = ['GLOBAL', 'CENTER', 'TEAM'];
    return validate_whitelist($scope_type, $valid_scopes);
}
