<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * TransformationEngine - Data Transformation for Risk Import Engine
 * 
 * Handles transformation of validated risk data to database-ready format:
 * - Converts text risk levels to numeric values
 * - Looks up owners/teams by name and converts to IDs
 * - Normalizes text fields
 * - Handles date formats
 * - Converts multi-select values to arrays
 * 
 * @package SimpleRisk
 * @subpackage Import
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

require_once(realpath(__DIR__ . '/../../includes/functions.php'));
require_once(realpath(__DIR__ . '/RiskModelEngine.php'));

class TransformationEngine {
    
    /**
     * Risk level text to numeric mapping
     */
    const RISK_LEVEL_MAP = [
        'very low' => 1,
        'low' => 2,
        'medium' => 3,
        'high' => 4,
        'very high' => 5,
        'critical' => 5,
        'severe' => 5,
        'extreme' => 5,
        // Vietnamese mappings
        'thấp' => 2,
        'trung bình' => 3,
        'cao' => 4,
        'rất cao' => 5,
        'rất thấp' => 1
    ];
    
    /**
     * CIA impact text to numeric mapping
     */
    const CIA_IMPACT_MAP = [
        'very low' => 1,
        'low' => 2,
        'medium' => 3,
        'high' => 4,
        'very high' => 5,
        'critical' => 5,
        // Vietnamese mappings
        'thấp' => 2,
        'trung bình' => 3,
        'cao' => 4,
        'rất cao' => 5,
        'rất thấp' => 1
    ];
    
    /**
     * Transform a single row of validated data
     * 
     * @param array $row Validated row data
     * @param array $options Transformation options
     *   - 'strict': bool (default: false) - fail on transformation errors
     *   - 'create_missing': bool (default: false) - create missing lookup values
     * 
     * @return array Transformation result
     *   - 'success': bool
     *   - 'transformed': array of transformed data
     *   - 'errors': array of error messages
     *   - 'warnings': array of warning messages
     */
    public static function transformRow($row, $options = []) {
        $defaults = [
            'strict' => false,
            'create_missing' => false
        ];
        
        $options = array_merge($defaults, $options);
        
        $result = [
            'success' => true,
            'transformed' => [],
            'errors' => [],
            'warnings' => []
        ];
        
        // Start with a copy of the original data
        $transformed = $row;

        // 0. Option 2 input layer: map OCE aliases + optional control Design Effectiveness.
        // Import NEVER computes CE for persistence — stores OCE (+ optional DE) only.
        if (!function_exists('ce_import_apply_option2_input_layer')) {
            require_once realpath(__DIR__ . '/../ce_import_option2.php');
        }
        $option2 = ce_import_apply_option2_input_layer($transformed);
        $transformed = $option2['row'];
        $transformed['import_ce_mode'] = $option2['mode'];
        foreach ($option2['warnings'] as $warning) {
            $result['warnings'][] = $warning;
        }
        
        // 1. Transform legacy risk levels (for backward-compatible DE derivation)
        self::transformRiskLevels($transformed, $result);
        
        // 2. Transform CIA impacts
        self::transformCIAImpacts($transformed, $result);

        // 3. Normalize OCE columns (legacy Excel CE_* → OCE fractions; feeds risk enrich)
        self::transformControlEffectiveness($transformed, $result);

        // 4. DE (direct exposure) / OCE quantitative model + preview scores via Option 2 CE
        RiskModelEngine::enrichRow($transformed, $result);

        if (!function_exists('risk_calculation_strip_import_score_injection')) {
            require_once realpath(__DIR__ . '/../risk_calculation.php');
        }
        $rejected_scores = risk_calculation_strip_import_score_injection($transformed);
        foreach ($rejected_scores as $field) {
            $result['warnings'][] = 'Ignored score column "' . $field . '" — scores are recalculated from likelihood/impact after import.';
        }
        
        // 3. Look up and convert IDs
        self::transformLookups($transformed, $result, $options);
        
        // 4. Normalize text fields
        self::transformTextFields($transformed, $result);
        
        // 5. Handle date formats
        self::transformDates($transformed, $result);
        
        // 6. Handle multi-select values
        self::transformMultiSelect($transformed, $result);

        // Final pass: strip score injection after all enrichment steps (Phase 1 SSOT).
        if (!function_exists('risk_calculation_strip_import_score_injection')) {
            require_once realpath(__DIR__ . '/../risk_calculation.php');
        }
        $late_rejected = risk_calculation_strip_import_score_injection($transformed);
        foreach ($late_rejected as $field) {
            $warning = 'Ignored score column "' . $field . '" — scores are recalculated from likelihood/impact after import.';
            if (!in_array($warning, $result['warnings'], true)) {
                $result['warnings'][] = $warning;
            }
        }
        
        $result['transformed'] = $transformed;
        
        // If strict mode and errors exist, mark as failed
        if ($options['strict'] && !empty($result['errors'])) {
            $result['success'] = false;
        }
        
        return $result;
    }
    
    /**
     * Transform multiple rows
     * 
     * @param array $rows Array of validated row data
     * @param array $options Transformation options
     * 
     * @return array Transformation results
     *   - 'success': bool (true if all rows transformed successfully)
     *   - 'transformed_rows': array of transformed rows
     *   - 'failed_rows': array of failed row indices
     *   - 'errors': array of all errors
     */
    public static function transformRows($rows, $options = []) {
        $result = [
            'success' => true,
            'transformed_rows' => [],
            'failed_rows' => [],
            'errors' => []
        ];
        
        foreach ($rows as $index => $row) {
            $transformed = self::transformRow($row, $options);
            
            if ($transformed['success']) {
                $result['transformed_rows'][$index] = $transformed['transformed'];
            } else {
                $result['success'] = false;
                $result['failed_rows'][] = $index;
                $result['errors'][] = "Row " . ($index + 1) . ": " . implode(', ', $transformed['errors']);
            }
        }
        
        return $result;
    }
    
    /**
     * Transform risk level text to numeric values
     * 
     * @param array &$transformed Reference to transformed data
     * @param array &$result Reference to result for errors/warnings
     */
    private static function transformRiskLevels(&$transformed, &$result) {
        $risk_level_fields = ['likelihood', 'impact', 'current_likelihood', 'current_impact', 'target_likelihood', 'target_impact'];
        
        foreach ($risk_level_fields as $field) {
            if (isset($transformed[$field]) && !empty($transformed[$field])) {
                $value = trim(strtolower((string)$transformed[$field]));
                
                // If already numeric, validate range
                if (is_numeric($value)) {
                    $numeric = (int)$value;
                    if ($numeric < 1 || $numeric > 10) {
                        $result['warnings'][] = "Field '{$field}' value {$numeric} is outside typical range (1-10)";
                    }
                    $transformed[$field] = $numeric;
                }
                // If text, convert to numeric
                elseif (isset(self::RISK_LEVEL_MAP[$value])) {
                    $transformed[$field] = self::RISK_LEVEL_MAP[$value];
                    $result['warnings'][] = "Field '{$field}' converted from '{$value}' to " . self::RISK_LEVEL_MAP[$value];
                }
                else {
                    $result['errors'][] = "Field '{$field}' has unrecognized value '{$transformed[$field]}'";
                    $transformed[$field] = null;
                }
            }
        }
    }
    
    /**
     * Transform CIA impact text to numeric values
     * 
     * @param array &$transformed Reference to transformed data
     * @param array &$result Reference to result for errors/warnings
     */
    private static function transformCIAImpacts(&$transformed, &$result) {
        $cia_fields = ['confidentiality_impact', 'integrity_impact', 'availability_impact'];
        
        foreach ($cia_fields as $field) {
            if (isset($transformed[$field]) && !empty($transformed[$field])) {
                $value = trim(strtolower((string)$transformed[$field]));
                
                // If already numeric, keep it
                if (is_numeric($value)) {
                    $transformed[$field] = (int)$value;
                }
                // If text, convert to numeric
                elseif (isset(self::CIA_IMPACT_MAP[$value])) {
                    $transformed[$field] = self::CIA_IMPACT_MAP[$value];
                    $result['warnings'][] = "CIA field '{$field}' converted from '{$value}' to " . self::CIA_IMPACT_MAP[$value];
                }
                else {
                    $result['errors'][] = "CIA field '{$field}' has unrecognized value '{$transformed[$field]}'";
                    $transformed[$field] = null;
                }
            }
        }
    }
    
    /**
     * Look up IDs for name-based fields
     * 
     * @param array &$transformed Reference to transformed data
     * @param array &$result Reference to result for errors/warnings
     * @param array $options Transformation options
     */
    private static function transformLookups(&$transformed, &$result, $options) {
        $db = db_open();
        
        // Transform owner to user ID
        if (isset($transformed['owner']) && !empty($transformed['owner'])) {
            $owner = trim((string)$transformed['owner']);
            
            if (!is_numeric($owner)) {
                // Look up by username, name, or email
                $stmt = $db->prepare("SELECT value FROM user WHERE username = :owner OR name = :owner OR email = :owner LIMIT 1");
                $stmt->bindParam(':owner', $owner);
                $stmt->execute();
                $user = $stmt->fetch();
                
                if ($user) {
                    $transformed['owner'] = (int)$user['value'];
                    $result['warnings'][] = "Owner '{$owner}' resolved to user ID {$user['value']}";
                } else {
                    $result['errors'][] = "Owner '{$owner}' not found in system";
                    $transformed['owner'] = null;
                }
            } else {
                $transformed['owner'] = (int)$owner;
            }
        }
        
        // Transform team to team ID
        if (isset($transformed['team']) && !empty($transformed['team'])) {
            self::resolveTeamField($transformed, $result, 'team', 'Team');
        }

        if (isset($transformed['mitigation_owner']) && !empty($transformed['mitigation_owner'])) {
            self::resolveUserField($transformed, $result, 'mitigation_owner', 'Mitigation owner');
        }

        if (isset($transformed['mitigation_team']) && !empty($transformed['mitigation_team'])) {
            self::resolveTeamField($transformed, $result, 'mitigation_team', 'Mitigation team');
        }

        if (isset($transformed['target_mitigation_team']) && !empty($transformed['target_mitigation_team'])) {
            self::resolveTeamField($transformed, $result, 'target_mitigation_team', 'Target mitigation team');
        }

        if (isset($transformed['target_mitigation_owner']) && !empty($transformed['target_mitigation_owner'])) {
            self::resolveUserField($transformed, $result, 'target_mitigation_owner', 'Target mitigation owner');
        }
        
        // Transform category to category ID
        if (isset($transformed['category']) && !empty($transformed['category'])) {
            $category = trim((string)$transformed['category']);
            
            if (!is_numeric($category)) {
                $stmt = $db->prepare("SELECT value FROM category WHERE name = :category LIMIT 1");
                $stmt->bindParam(':category', $category);
                $stmt->execute();
                $cat_record = $stmt->fetch();
                
                if ($cat_record) {
                    $transformed['category'] = (int)$cat_record['value'];
                    $result['warnings'][] = "Category '{$category}' resolved to ID {$cat_record['value']}";
                } else {
                    $result['warnings'][] = "Category '{$category}' not found, will be set to null";
                    $transformed['category'] = null;
                }
            } else {
                $transformed['category'] = (int)$category;
            }
        }
        
        // Transform source to source ID
        if (isset($transformed['source']) && !empty($transformed['source'])) {
            $source = trim((string)$transformed['source']);
            
            if (!is_numeric($source)) {
                $stmt = $db->prepare("SELECT value FROM source WHERE name = :source LIMIT 1");
                $stmt->bindParam(':source', $source);
                $stmt->execute();
                $src_record = $stmt->fetch();
                
                if ($src_record) {
                    $transformed['source'] = (int)$src_record['value'];
                    $result['warnings'][] = "Source '{$source}' resolved to ID {$src_record['value']}";
                } else {
                    $result['warnings'][] = "Source '{$source}' not found, will be set to null";
                    $transformed['source'] = null;
                }
            } else {
                $transformed['source'] = (int)$source;
            }
        }
        
        // Transform location to location ID
        if (isset($transformed['location']) && !empty($transformed['location'])) {
            $location = trim((string)$transformed['location']);
            
            if (!is_numeric($location)) {
                $stmt = $db->prepare("SELECT value FROM location WHERE name = :location LIMIT 1");
                $stmt->bindParam(':location', $location);
                $stmt->execute();
                $loc_record = $stmt->fetch();
                
                if ($loc_record) {
                    $transformed['location'] = (int)$loc_record['value'];
                    $result['warnings'][] = "Location '{$location}' resolved to ID {$loc_record['value']}";
                } else {
                    $result['warnings'][] = "Location '{$location}' not found, will be set to null";
                    $transformed['location'] = null;
                }
            } else {
                $transformed['location'] = (int)$location;
            }
        }

        // Transform regulation (Control Regulation) to framework ID
        if (isset($transformed['regulation']) && !empty($transformed['regulation'])) {
            $regulation = trim((string)$transformed['regulation']);

            if (!is_numeric($regulation)) {
                if (function_exists('get_value_by_name')) {
                    $reg_value = get_value_by_name('frameworks', $regulation);
                    if ($reg_value !== null) {
                        $transformed['regulation'] = (int)$reg_value;
                        $result['warnings'][] = "Regulation '{$regulation}' resolved to ID {$reg_value}";
                    } else {
                        $result['warnings'][] = "Regulation '{$regulation}' not found, will be set to null";
                        $transformed['regulation'] = null;
                    }
                }
            } else {
                $transformed['regulation'] = (int)$regulation;
            }
        }

        db_close($db);
    }

    /**
     * Resolve a user reference (username, name, email, or numeric id).
     */
    private static function resolveUserField(array &$transformed, array &$result, string $field, string $label): void {
        $raw = trim((string) $transformed[$field]);
        if ($raw === '') {
            return;
        }

        if (is_numeric($raw)) {
            $transformed[$field] = (int) $raw;
            return;
        }

        $db = db_open();
        $stmt = $db->prepare("SELECT value FROM user WHERE username = :owner OR name = :owner OR email = :owner LIMIT 1");
        $stmt->bindParam(':owner', $raw);
        $stmt->execute();
        $user = $stmt->fetch();
        db_close($db);

        if ($user) {
            $transformed[$field] = (int) $user['value'];
            $result['warnings'][] = "{$label} '{$raw}' resolved to user ID {$user['value']}";
            return;
        }

        $result['errors'][] = "{$label} '{$raw}' not found in system";
        $transformed[$field] = null;
    }

    /**
     * Resolve a team reference (name or numeric id).
     */
    private static function resolveTeamField(array &$transformed, array &$result, string $field, string $label): void {
        $raw = trim((string) $transformed[$field]);
        if ($raw === '') {
            return;
        }

        if (is_numeric($raw)) {
            $transformed[$field] = (int) $raw;
            return;
        }

        $db = db_open();
        $stmt = $db->prepare(
            'SELECT value FROM team
             WHERE TRIM(name) = TRIM(:team) OR LOWER(TRIM(name)) = LOWER(TRIM(:team))
             LIMIT 1'
        );
        $stmt->bindParam(':team', $raw);
        $stmt->execute();
        $team_record = $stmt->fetch();
        db_close($db);

        if ($team_record) {
            $transformed[$field] = (int) $team_record['value'];
            $result['warnings'][] = "{$label} '{$raw}' resolved to team ID {$team_record['value']}";
            return;
        }

        $result['errors'][] = "{$label} '{$raw}' not found in system";
        $transformed[$field] = null;
    }
    
    /**
     * Normalize text fields
     * 
     * @param array &$transformed Reference to transformed data
     * @param array &$result Reference to result for errors/warnings
     */
    private static function transformTextFields(&$transformed, &$result) {
        $text_fields = ['subject', 'assessment', 'notes', 'current_solution', 'security_requirements', 'security_recommendations'];
        $multiline_fields = ['assessment', 'notes', 'current_solution', 'security_requirements', 'security_recommendations'];

        foreach ($text_fields as $field) {
            if (isset($transformed[$field]) && !empty($transformed[$field])) {
                $value = trim((string) $transformed[$field]);
                $value = str_replace(["\r\n", "\r"], "\n", $value);

                if (in_array($field, $multiline_fields, true)) {
                    $lines = explode("\n", $value);
                    $lines = array_map('trim', $lines);
                    $transformed[$field] = implode("\n", $lines);
                } else {
                    $transformed[$field] = preg_replace('/\s+/', ' ', $value);
                }
            }
        }
    }
    
    /**
     * Handle date format transformations
     * 
     * @param array &$transformed Reference to transformed data
     * @param array &$result Reference to result for errors/warnings
     */
    private static function transformDates(&$transformed, &$result) {
        $date_fields = ['submission_date', 'review_date', 'next_review_date', 'planning_date'];
        
        foreach ($date_fields as $field) {
            if (isset($transformed[$field]) && !empty($transformed[$field])) {
                $value = trim((string)$transformed[$field]);
                
                // Try to parse various date formats
                $parsed_date = self::parseDate($value);
                
                if ($parsed_date) {
                    $transformed[$field] = $parsed_date;
                } else {
                    $result['warnings'][] = "Field '{$field}' has unrecognized date format '{$value}'";
                    $transformed[$field] = null;
                }
            }
        }
    }
    
    /**
     * Parse date from various formats
     * 
     * @param string $date_string Date string to parse
     * @return string|null Formatted date (Y-m-d) or null
     */
    private static function parseDate($date_string) {
        $formats = [
            'Y-m-d',
            'd/m/Y',
            'm/d/Y',
            'd-m-Y',
            'm-d-Y',
            'Y/m/d',
            'd.m.Y',
            'Y.m.d'
        ];
        
        foreach ($formats as $format) {
            $date = DateTime::createFromFormat($format, $date_string);
            if ($date && $date->format($format) === $date_string) {
                return $date->format('Y-m-d');
            }
        }
        
        // Try strtotime as fallback
        $timestamp = strtotime($date_string);
        if ($timestamp !== false) {
            return date('Y-m-d', $timestamp);
        }
        
        return null;
    }
    
    /**
     * Handle multi-select value transformations
     * 
     * @param array &$transformed Reference to transformed data
     * @param array &$result Reference to result for errors/warnings
     */
    private static function transformMultiSelect(&$transformed, &$result) {
        $multi_fields = ['additional_stakeholders', 'technologies', 'related_teams'];
        
        foreach ($multi_fields as $field) {
            if (isset($transformed[$field]) && !empty($transformed[$field])) {
                $value = trim((string)$transformed[$field]);
                
                // Split by common delimiters
                $values = preg_split('/[,;|]/', $value);
                $values = array_map('trim', $values);
                $values = array_filter($values); // Remove empty
                
                if (count($values) > 1) {
                    $transformed[$field] = array_values($values);
                    $result['warnings'][] = "Field '{$field}' split into " . count($values) . " values";
                }
            }
        }
    }
    
    /**
     * Get risk level mapping
     * 
     * @return array Risk level text to numeric mapping
     */
    public static function getRiskLevelMap() {
        return self::RISK_LEVEL_MAP;
    }
    
    /**
     * Get CIA impact mapping
     * 
     * @return array CIA impact text to numeric mapping
     */
    public static function getCIAImpactMap() {
        return self::CIA_IMPACT_MAP;
    }
    
    /**
     * Convert risk level text to numeric
     * 
     * @param string $level_text Risk level text
     * @return int|null Numeric level or null
     */
    public static function riskLevelToNumeric($level_text) {
        $level_text = mb_strtolower(trim((string)$level_text));
        return isset(self::RISK_LEVEL_MAP[$level_text]) ? self::RISK_LEVEL_MAP[$level_text] : null;
    }
    
    /**
     * Convert CIA impact text to numeric
     * 
     * @param string $impact_text CIA impact text
     * @return int|null Numeric impact or null
     */
    public static function ciaImpactToNumeric($impact_text) {
        $impact_text = mb_strtolower(trim((string)$impact_text));
        return isset(self::CIA_IMPACT_MAP[$impact_text]) ? self::CIA_IMPACT_MAP[$impact_text] : null;
    }

    /**
     * Normalize OCE import columns to fractions + optional levels.
     * Values are Operational Effectiveness (OCE); CE is never computed here.
     */
    private static function transformControlEffectiveness(&$transformed, &$result) {
        $ce_keys = ['ce_likelihood', 'ce_impact', 'ce_level', 'ce_level_l', 'ce_level_i'];
        $has_ce = false;
        foreach ($ce_keys as $k) {
            if (isset($transformed[$k]) && $transformed[$k] !== '' && $transformed[$k] !== null) {
                $has_ce = true;
                break;
            }
        }
        if (!$has_ce) {
            return;
        }

        if (!function_exists('ce_scale_parse_input')) {
            require_once realpath(__DIR__ . '/../ce_scale.php');
        }

        $unified = null;
        if (isset($transformed['ce_level']) && $transformed['ce_level'] !== '') {
            $unified = ce_scale_parse_input($transformed['ce_level']);
            if (isset($unified['error'])) {
                $result['warnings'][] = 'OCE level column: ' . $unified['error'];
            }
        }

        $el = null;
        $ei = null;
        $level_l = null;
        $level_i = null;

        if (isset($transformed['ce_likelihood']) && $transformed['ce_likelihood'] !== '') {
            $parsed = ce_scale_parse_input($transformed['ce_likelihood']);
            $el = $parsed['percent'];
            $level_l = $parsed['level'];
            if (isset($parsed['error'])) {
                $result['warnings'][] = 'OCE likelihood: ' . $parsed['error'];
            }
        } elseif ($unified !== null) {
            $el = $unified['percent'];
            $level_l = $unified['level'];
        }

        if (isset($transformed['ce_impact']) && $transformed['ce_impact'] !== '') {
            $parsed = ce_scale_parse_input($transformed['ce_impact']);
            $ei = $parsed['percent'];
            $level_i = $parsed['level'];
            if (isset($parsed['error'])) {
                $result['warnings'][] = 'OCE impact: ' . $parsed['error'];
            }
        } elseif ($unified !== null) {
            $ei = $unified['percent'];
            $level_i = $unified['level'];
        }

        if (isset($transformed['ce_level_l']) && $transformed['ce_level_l'] !== '') {
            $parsed = ce_scale_parse_input($transformed['ce_level_l']);
            $el = $parsed['percent'];
            $level_l = $parsed['level'];
        }
        if (isset($transformed['ce_level_i']) && $transformed['ce_level_i'] !== '') {
            $parsed = ce_scale_parse_input($transformed['ce_level_i']);
            $ei = $parsed['percent'];
            $level_i = $parsed['level'];
        }

        if ($el !== null) {
            $transformed['ce_el_fraction'] = $el;
            $transformed['ce_level_l'] = $level_l;
        }
        if ($ei !== null) {
            $transformed['ce_ei_fraction'] = $ei;
            $transformed['ce_level_i'] = $level_i;
        }

        self::transformTargetControlEffectiveness($transformed, $result);
    }

    /**
     * Normalize target/planned CE columns (Option 2 + scalar ce_target fallback).
     */
    private static function transformTargetControlEffectiveness(&$transformed, &$result) {
        $target_keys = ['ce_target_likelihood', 'ce_target_impact', 'ce_target'];
        $has_target = false;
        foreach ($target_keys as $k) {
            if (isset($transformed[$k]) && $transformed[$k] !== '' && $transformed[$k] !== null) {
                $has_target = true;
                break;
            }
        }
        if (!$has_target) {
            return;
        }

        if (!function_exists('ce_scale_parse_input')) {
            require_once realpath(__DIR__ . '/../ce_scale.php');
        }

        $tl = null;
        $ti = null;

        if (isset($transformed['ce_target_likelihood']) && $transformed['ce_target_likelihood'] !== '') {
            $parsed = ce_scale_parse_input($transformed['ce_target_likelihood']);
            $tl = $parsed['percent'];
            if (isset($parsed['error'])) {
                $result['warnings'][] = 'CE target likelihood: ' . $parsed['error'];
            }
        }
        if (isset($transformed['ce_target_impact']) && $transformed['ce_target_impact'] !== '') {
            $parsed = ce_scale_parse_input($transformed['ce_target_impact']);
            $ti = $parsed['percent'];
            if (isset($parsed['error'])) {
                $result['warnings'][] = 'CE target impact: ' . $parsed['error'];
            }
        }

        if ($tl === null && $ti === null && isset($transformed['ce_target']) && $transformed['ce_target'] !== '') {
            $parsed = ce_scale_parse_input($transformed['ce_target']);
            $tl = $parsed['percent'];
            $ti = $parsed['percent'];
            if (isset($parsed['error'])) {
                $result['warnings'][] = 'CE target: ' . $parsed['error'];
            }
        } elseif ($tl !== null && $ti === null) {
            $ti = $tl;
        } elseif ($ti !== null && $tl === null) {
            $tl = $ti;
        }

        if ($tl !== null) {
            $transformed['ce_target_likelihood'] = $tl;
        }
        if ($ti !== null) {
            $transformed['ce_target_impact'] = $ti;
        }
    }
}
