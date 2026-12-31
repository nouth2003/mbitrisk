<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * ValidationEngine - Data Validation for Risk Import Engine
 * 
 * Handles validation of risk data including:
 * - Required fields validation
 * - Format validation
 * - Business validation (owner exists, risk level valid, etc.)
 * - ISO validation (optional)
 * 
 * @package SimpleRisk
 * @subpackage Import
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

require_once(realpath(__DIR__ . '/../../includes/functions.php'));
require_once(realpath(__DIR__ . '/RiskModelEngine.php'));

class ValidationEngine {
    
    /**
     * Required fields for risk creation
     */
    private static $requiredFields = [
        'subject',
        'team'
    ];
    
    /**
     * Optional but recommended fields
     */
    const RECOMMENDED_FIELDS = [
        'owner',
        'assessment',
        'de',
        'ce_current',
    ];
    
    /**
     * Validate a single row of data
     * 
     * @param array $row Row data to validate
     * @param array $options Validation options
     *   - 'strict': bool (default: true) - fail on any error
     *   - 'iso_validation': bool (default: false) - enable ISO validation
     *   - 'custom_validators': array - custom validator functions
     * 
     * @return array Validation result
     *   - 'valid': bool
     *   - 'errors': array of error messages
     *   - 'warnings': array of warning messages
     */
    public static function validateRow($row, $options = []) {
        $defaults = [
            'strict' => true,
            'iso_validation' => false,
            'custom_validators' => []
        ];
        
        $options = array_merge($defaults, $options);
        
        $result = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];
        
        // 1. Required fields validation
        $required_result = self::validateRequiredFields($row);
        if (!$required_result['valid']) {
            $result['valid'] = false;
            $result['errors'] = array_merge($result['errors'], $required_result['errors']);
        }
        
        // 2. Format validation
        $format_result = self::validateFormats($row);
        if (!$format_result['valid']) {
            $result['valid'] = false;
            $result['errors'] = array_merge($result['errors'], $format_result['errors']);
        }
        $result['warnings'] = array_merge($result['warnings'], $format_result['warnings']);
        
        // 3. DE / CE quantitative model validation
        $risk_model_result = RiskModelEngine::validateRow($row);
        if (!$risk_model_result['valid']) {
            $result['valid'] = false;
            $result['errors'] = array_merge($result['errors'], $risk_model_result['errors']);
        }
        $result['warnings'] = array_merge($result['warnings'], $risk_model_result['warnings']);
        
        // 4. Business validation
        $business_result = self::validateBusinessRules($row);
        if (!$business_result['valid']) {
            $result['valid'] = false;
            $result['errors'] = array_merge($result['errors'], $business_result['errors']);
        }
        $result['warnings'] = array_merge($result['warnings'], $business_result['warnings']);
        
        // 5. ISO validation (if enabled)
        if ($options['iso_validation']) {
            $iso_result = self::validateISO($row);
            if (!$iso_result['valid']) {
                $result['valid'] = false;
                $result['errors'] = array_merge($result['errors'], $iso_result['errors']);
            }
            $result['warnings'] = array_merge($result['warnings'], $iso_result['warnings']);
        }
        
        // 6. Custom validators
        foreach ($options['custom_validators'] as $validator) {
            if (is_callable($validator)) {
                $custom_result = call_user_func($validator, $row);
                if (!$custom_result['valid']) {
                    $result['valid'] = false;
                    $result['errors'] = array_merge($result['errors'], $custom_result['errors'] ?? []);
                }
                $result['warnings'] = array_merge($result['warnings'], $custom_result['warnings'] ?? []);
            }
        }
        
        return $result;
    }
    
    /**
     * Validate multiple rows
     * 
     * @param array $rows Array of row data
     * @param array $options Validation options
     * 
     * @return array Validation results
     *   - 'valid_rows': int
     *   - 'invalid_rows': int
     *   - 'row_results': array of validation results per row
     *   - 'all_errors': array of all errors across all rows
     */
    public static function validateRows($rows, $options = []) {
        $result = [
            'valid_rows' => 0,
            'invalid_rows' => 0,
            'row_results' => [],
            'all_errors' => []
        ];
        
        foreach ($rows as $index => $row) {
            $validation = self::validateRow($row, $options);
            $result['row_results'][$index] = $validation;
            
            if ($validation['valid']) {
                $result['valid_rows']++;
            } else {
                $result['invalid_rows']++;
                foreach ($validation['errors'] as $error) {
                    $result['all_errors'][] = "Row " . ($index + 1) . ": " . $error;
                }
            }
        }
        
        return $result;
    }
    
    /**
     * Validate required fields
     * 
     * @param array $row Row data
     * @return array Validation result
     */
    private static function validateRequiredFields($row) {
        $result = [
            'valid' => true,
            'errors' => []
        ];
        
        foreach (self::$requiredFields as $field) {
            if (!isset($row[$field]) || trim((string)$row[$field]) === '') {
                $result['valid'] = false;
                $result['errors'][] = "Required field '{$field}' is missing or empty";
            }
        }
        
        return $result;
    }
    
    /**
     * Validate field formats
     * 
     * @param array $row Row data
     * @return array Validation result
     */
    private static function validateFormats($row) {
        $result = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];
        
        // Validate email format for owner if it looks like an email
        if (isset($row['owner']) && !empty($row['owner'])) {
            $owner = trim((string)$row['owner']);
            if (filter_var($owner, FILTER_VALIDATE_EMAIL) === false) {
                // It might be a username or ID, not an error
                $result['warnings'][] = "Owner field does not appear to be a valid email (may be username or ID)";
            }
        }
        
        // Legacy numeric risk levels (backward compat for DE derivation)
        $legacy_numeric_fields = ['likelihood', 'impact', 'current_likelihood', 'current_impact', 'target_likelihood', 'target_impact'];
        foreach ($legacy_numeric_fields as $field) {
            if (isset($row[$field]) && !empty($row[$field])) {
                $value = trim((string)$row[$field]);
                if (!is_numeric($value) && !self::isTextRiskLevel($value)) {
                    $result['warnings'][] = "Legacy field '{$field}' should be numeric or a valid risk level text";
                }
            }
        }

        // DE / CE format hints on raw mapped values
        foreach (['de'] as $field) {
            if (isset($row[$field]) && $row[$field] !== '' && !is_numeric($row[$field])) {
                $result['warnings'][] = "Field '{$field}' should be numeric (>= 0)";
            }
        }
        foreach (['ce_current', 'ce_target'] as $field) {
            if (isset($row[$field]) && $row[$field] !== '' && !is_numeric($row[$field])) {
                $parsed = RiskModelEngine::normalizeCe($row[$field]);
                if ($parsed['error']) {
                    $result['warnings'][] = "Field '{$field}' should be 0–1, 0–100%, or qualitative CE text";
                }
            }
        }
        
        // Validate CIA impact values (1-5)
        $cia_fields = ['confidentiality_impact', 'integrity_impact', 'availability_impact'];
        foreach ($cia_fields as $field) {
            if (isset($row[$field]) && !empty($row[$field])) {
                $value = trim((string)$row[$field]);
                if (!is_numeric($value) && !self::isTextCIAImpact($value)) {
                    $result['errors'][] = "Field '{$field}' must be numeric (1-5) or valid CIA impact text";
                    $result['valid'] = false;
                }
            }
        }
        
        return $result;
    }
    
    /**
     * Validate business rules
     * 
     * @param array $row Row data
     * @return array Validation result
     */
    private static function validateBusinessRules($row) {
        $result = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];
        
        $db = db_open();
        
        // Validate owner exists (if provided as username/email/ID)
        if (isset($row['owner']) && !empty($row['owner'])) {
            $owner = trim((string)$row['owner']);
            
            // Try to find by ID
            if (is_numeric($owner)) {
                $stmt = $db->prepare("SELECT value FROM user WHERE value = :owner LIMIT 1");
                $stmt->bindParam(':owner', $owner, PDO::PARAM_INT);
                $stmt->execute();
                $exists = $stmt->fetch();
                
                if (!$exists) {
                    $result['errors'][] = "Owner ID '{$owner}' does not exist in system";
                    $result['valid'] = false;
                }
            } else {
                // Try to find by username, name, or email
                $stmt = $db->prepare("SELECT value FROM user WHERE username = :owner OR name = :owner OR email = :owner LIMIT 1");
                $stmt->bindParam(':owner', $owner);
                $stmt->execute();
                $exists = $stmt->fetch();
                
                if (!$exists) {
                    $result['warnings'][] = "Owner '{$owner}' not found by username, name, or email (may be invalid)";
                }
            }
        }
        
        // Validate team exists (if provided)
        if (isset($row['team']) && !empty($row['team'])) {
            $team = trim((string)$row['team']);
            
            // Try to find by ID
            if (is_numeric($team)) {
                $stmt = $db->prepare("SELECT value FROM team WHERE value = :team LIMIT 1");
                $stmt->bindParam(':team', $team, PDO::PARAM_INT);
                $stmt->execute();
                $exists = $stmt->fetch();
                
                if (!$exists) {
                    $result['errors'][] = "Team ID '{$team}' does not exist in system";
                    $result['valid'] = false;
                }
            } else {
                // Try to find by name
                $stmt = $db->prepare("SELECT value FROM team WHERE name = :team LIMIT 1");
                $stmt->bindParam(':team', $team);
                $stmt->execute();
                $exists = $stmt->fetch();
                
                if (!$exists) {
                    $result['errors'][] = "Team '{$team}' does not exist in system";
                    $result['valid'] = false;
                }
            }
        }
        
        // Validate category exists (if provided)
        if (isset($row['category']) && !empty($row['category'])) {
            $category = trim((string)$row['category']);
            
            if (is_numeric($category)) {
                $stmt = $db->prepare("SELECT value FROM category WHERE value = :category LIMIT 1");
                $stmt->bindParam(':category', $category, PDO::PARAM_INT);
                $stmt->execute();
                $exists = $stmt->fetch();
                
                if (!$exists) {
                    $result['warnings'][] = "Category ID '{$category}' does not exist in system";
                }
            } else {
                $stmt = $db->prepare("SELECT value FROM category WHERE name = :category LIMIT 1");
                $stmt->bindParam(':category', $category);
                $stmt->execute();
                $exists = $stmt->fetch();
                
                if (!$exists) {
                    $result['warnings'][] = "Category '{$category}' does not exist in system";
                }
            }
        }
        
        // Validate source exists (if provided)
        if (isset($row['source']) && !empty($row['source'])) {
            $source = trim((string)$row['source']);
            
            if (is_numeric($source)) {
                $stmt = $db->prepare("SELECT value FROM source WHERE value = :source LIMIT 1");
                $stmt->bindParam(':source', $source, PDO::PARAM_INT);
                $stmt->execute();
                $exists = $stmt->fetch();
                
                if (!$exists) {
                    $result['warnings'][] = "Source ID '{$source}' does not exist in system";
                }
            } else {
                $stmt = $db->prepare("SELECT value FROM source WHERE name = :source LIMIT 1");
                $stmt->bindParam(':source', $source);
                $stmt->execute();
                $exists = $stmt->fetch();
                
                if (!$exists) {
                    $result['warnings'][] = "Source '{$source}' does not exist in system";
                }
            }
        }
        
        db_close($db);
        
        return $result;
    }
    
    /**
     * Validate ISO requirements (optional)
     * 
     * @param array $row Row data
     * @return array Validation result
     */
    private static function validateISO($row) {
        $result = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];
        
        // ISO 27001 requires: asset, threat, vulnerability
        $iso_required = ['affected_assets'];
        
        foreach ($iso_required as $field) {
            if (!isset($row[$field]) || trim((string)$row[$field]) === '') {
                $result['valid'] = false;
                $result['errors'][] = "ISO validation: Required field '{$field}' is missing";
            }
        }
        
        // Threat catalog is recommended for ISO
        if (!isset($row['threat_catalog']) || trim((string)$row['threat_catalog']) === '') {
            $result['warnings'][] = "ISO validation: Threat catalog is recommended for ISO 27001 compliance";
        }
        
        return $result;
    }
    
    /**
     * Check if value is a text risk level (e.g., "High", "Medium", "Low")
     * 
     * @param string $value Value to check
     * @return bool True if valid text risk level
     */
    private static function isTextRiskLevel($value) {
        $value = mb_strtolower(trim((string)$value));
        $valid_levels = ['very low', 'low', 'medium', 'high', 'very high', 'critical', 'severe', 'extreme'];
        return in_array($value, $valid_levels);
    }
    
    /**
     * Check if value is a text CIA impact (e.g., "High", "Medium", "Low")
     * 
     * @param string $value Value to check
     * @return bool True if valid text CIA impact
     */
    private static function isTextCIAImpact($value) {
        $value = mb_strtolower(trim((string)$value));
        $valid_impacts = ['very low', 'low', 'medium', 'high', 'very high', 'critical', 'severe', 'extreme'];
        return in_array($value, $valid_impacts);
    }
    
    /**
     * Get required fields list
     * 
     * @return array Required field names
     */
    public static function getRequiredFields() {
        return self::$requiredFields;
    }
    
    /**
     * Get recommended fields list
     * 
     * @return array Recommended field names
     */
    public static function getRecommendedFields() {
        return self::RECOMMENDED_FIELDS;
    }
    
    /**
     * Add custom required field
     * 
     * @param string $field Field name
     */
    public static function addRequiredField($field) {
        if (!in_array($field, self::$requiredFields)) {
            self::$requiredFields[] = $field;
        }
    }
    
    /**
     * Remove required field
     * 
     * @param string $field Field name
     */
    public static function removeRequiredField($field) {
        $index = array_search($field, self::$requiredFields);
        if ($index !== false) {
            unset(self::$requiredFields[$index]);
            self::$requiredFields = array_values(self::$requiredFields);
        }
    }
}
