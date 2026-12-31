<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Modern Password Hashing Library
 * 
 * Provides secure password hashing using PHP's built-in password_hash()
 * Supports Argon2ID (preferred) and BCRYPT (fallback)
 * Maintains backward compatibility with existing bcrypt hashes
 */

/**
 * Hash a password using modern algorithms
 * 
 * @param string $password Plain text password
 * @return string Hashed password
 */
function hash_password($password) {
    // Use BCRYPT for database compatibility (fits in binary(60))
    // Argon2ID hashes are too long for current schema
    $options = [
        'cost' => 12 // Higher cost than legacy (10) for better security
    ];
    return password_hash($password, PASSWORD_BCRYPT, $options);
}

/**
 * Verify a password against a hash
 * 
 * @param string $password Plain text password
 * @param string $hash Hashed password
 * @return bool True if password matches
 */
function verify_password($password, $hash) {
    // First try modern password_verify()
    if (password_verify($password, $hash)) {
        return true;
    }
    
    // Fallback to legacy crypt() for existing bcrypt hashes
    // Extract salt from hash if it's a bcrypt hash
    if (strpos($hash, '$2a$') === 0 || strpos($hash, '$2y$') === 0) {
        $salt = substr($hash, 0, 29); // bcrypt salt is 29 characters
        $legacy_hash = crypt($password, $salt);
        return hash_equals($hash, $legacy_hash);
    }
    
    return false;
}

/**
 * Check if a password hash needs rehashing
 * 
 * @param string $hash Hashed password
 * @return bool True if hash should be rehashed
 */
function check_password_needs_rehash($hash) {
    // Check if it's a legacy bcrypt hash (using MD5 in salt)
    if (strpos($hash, '$2a$15$') === 0) {
        return true;
    }
    
    // Check if it's using modern password_hash()
    if (password_needs_rehash($hash, PASSWORD_ARGON2ID) || 
        password_needs_rehash($hash, PASSWORD_BCRYPT)) {
        return true;
    }
    
    return false;
}

/**
 * Rehash a password (should be called after successful login)
 * 
 * @param string $password Plain text password
 * @param string $old_hash Old hash
 * @param int $user_id User ID for database update
 * @return bool True if rehash was successful
 */
function rehash_password_if_needed($password, $old_hash, $user_id) {
    if (!check_password_needs_rehash($old_hash)) {
        return false;
    }
    
    $new_hash = hash_password($password);
    
    // Update database with new hash
    $db = db_open();
    $stmt = $db->prepare("UPDATE user SET salt = :new_hash WHERE value = :user_id");
    $stmt->bindParam(':new_hash', $new_hash, PDO::PARAM_STR);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $result = $stmt->execute();
    db_close($db);
    
    return $result !== false;
}

/**
 * Detect the type of password hash
 * 
 * @param string $hash Hashed password
 * @return string Hash type: 'argon2', 'bcrypt', 'legacy_bcrypt', 'md5', 'sha1', 'unknown'
 */
function detect_hash_type($hash) {
    if (empty($hash)) {
        return 'unknown';
    }
    
    // Argon2 hashes (most secure)
    if (strpos($hash, '$argon2id$') === 0 || strpos($hash, '$argon2i$') === 0) {
        return 'argon2';
    }
    
    // Modern bcrypt hashes (password_hash generated)
    if (strpos($hash, '$2y$') === 0) {
        return 'bcrypt';
    }
    
    // Legacy bcrypt hashes (current SimpleRisk format)
    if (strpos($hash, '$2a$') === 0) {
        return 'legacy_bcrypt';
    }
    
    // MD5 hashes (32 hex characters)
    if (preg_match('/^[a-f0-9]{32}$/i', $hash)) {
        return 'md5';
    }
    
    // SHA1 hashes (40 hex characters)  
    if (preg_match('/^[a-f0-9]{40}$/i', $hash)) {
        return 'sha1';
    }
    
    // Plain text detection (should not happen but handle gracefully)
    if (!preg_match('/^\$[a-zA-Z0-9\.]+\$/i', $hash) && strlen($hash) < 50) {
        return 'plaintext';
    }
    
    return 'unknown';
}

/**
 * Check if password hash needs migration to modern format
 * 
 * @param string $hash Hashed password
 * @return bool True if hash should be migrated
 */
function should_migrate_hash($hash) {
    $type = detect_hash_type($hash);
    
    // Migrate legacy bcrypt ($2a$) to modern bcrypt ($2y$) 
    // Also migrate MD5/SHA1/plain text if any exist
    return $type === 'legacy_bcrypt' || $type === 'md5' || $type === 'sha1' || $type === 'plaintext';
}

/**
 * Migrate legacy password hash to modern format
 * 
 * @param string $password Plain text password (only available during login)
 * @param string $old_hash Old hash to verify against
 * @param int $user_id User ID for database update
 * @return bool True if migration was successful
 */
function migrate_password_hash($password, $old_hash, $user_id) {
    // First verify the old password
    if (!verify_password($password, $old_hash)) {
        return false;
    }
    
    // Generate new modern hash
    $new_hash = hash_password($password);
    
    // Update database - store new hash in password field, clear salt field
    $db = db_open();
    $stmt = $db->prepare("UPDATE user SET password = :new_hash, salt = '' WHERE value = :user_id");
    $stmt->bindParam(':new_hash', $new_hash, PDO::PARAM_STR);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $result = $stmt->execute();
    db_close($db);
    
    if ($result) {
        error_log("PASSWORD MIGRATION: Successfully migrated user_id {$user_id} from " . detect_hash_type($old_hash) . " to modern bcrypt");
    }
    
    return $result !== false;
}
