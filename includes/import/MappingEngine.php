<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * MappingEngine - Dynamic Field Mapping for Risk Import Engine
 * 
 * Handles mapping of parsed file columns to system risk fields
 * Supports flexible mapping configurations and custom fields
 * 
 * @package SimpleRisk
 * @subpackage Import
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

class MappingEngine {
    
    /**
     * Default mapping configuration for standard risk fields
     * Maps common column names to system field names
     */
    const DEFAULT_MAPPING = [
        // Prefix Code
        'prefix_code' => ['prefix_code', 'prefix', 'tiền tố', 'mã tiền tố'],

        // Status
        'status' => ['status', 'tình trạng', 'state', 'Status'],
        'approval_status' => [
            'approval_status', 'approval status', 'approval', 'phê duyệt', 'trạng thái phê duyệt',
        ],

        // External / legacy code
        'reference_id' => ['reference_id', 'external reference', 'external reference id', 'risk code old', 'risk_code_old'],
        'external_id' => ['external_id', 'external id', 'external key', 'mã ngoài', 'id ngoài'],
        
        // Subject/Title
        'subject' => ['subject', 'title', 'risk name', 'risk_name', 'tên rủi ro', 'Tên Rủi ro'],
        
        // Assessment/Description
        'assessment' => [
            'assessment', 'description', 'risk description', 'risk assessment',
            'mô tả chi tiết về rủi ro', 'Mô tả chi tiết về rủi ro',
        ],
        
        // Affected Assets
        'affected_assets' => ['affected_assets', 'assets', 'tài sản bị ảnh hưởng', 'Tài sản bị ảnh hưởng'],
        
        // Team
        'team' => ['team', 'functional unit', 'đơn vị chức năng', 'Đơn vị chức năng', 'Team'],

        // Direct Exposure (DE) — quantitative inherent risk (NOT control Design Effectiveness)
        'de' => [
            'direct exposure', 'direct_exposure', 'inherent_risk', 'inherent risk',
            'rủi ro cố hữu', 'phơi nhiễm trực tiếp', '7. inherent_risk',
            // Bare "de" still maps here for legacy files that use Direct Exposure column named DE
            'de',
        ],
        // Control Design Effectiveness (Option 2) — stored on framework_controls, never computed CE
        'design_effectiveness' => [
            'design_effectiveness', 'design effectiveness', 'control design effectiveness',
            'ce_design', 'ce design', 'ce_design_percent', 'control_de', 'control de',
            'hiệu quả thiết kế', 'hiệu quả thiết kế kiểm soát', 'design ce',
        ],
        'design_effectiveness_l' => [
            'design_effectiveness_l', 'design effectiveness l', 'de_l', 'de l',
            'control de likelihood', 'design likelihood',
        ],
        'design_effectiveness_i' => [
            'design_effectiveness_i', 'design effectiveness i', 'de_i', 'de i',
            'control de impact', 'design impact',
        ],
        // Global control definition match key (P3)
        'control_name' => [
            'control_name', 'control name', 'control', 'framework control', 'framework_control',
            'short_name', 'control title', 'tên kiểm soát', 'kiểm soát',
        ],
        'control_definition_id' => [
            'control_definition_id', 'control definition id', 'control_id', 'control id',
            'framework_control_id', 'definition_id',
        ],
        'ce_current' => [
            'ce_current', 'ce current', 'current ce', 'control effectiveness current',
            'oce_current', 'oce current', 'operational effectiveness current',
            'hiệu quả kiểm soát hiện tại', 'ce hiện tại',
        ],
        'ce_target' => [
            'ce_target', 'ce target', 'target ce', 'residual ce', 'planned ce',
            'oce_target', 'oce target', 'operational effectiveness target',
            'hiệu quả kiểm soát mục tiêu', 'ce mục tiêu', 'ce còn lại',
        ],

        // Legacy inherent scoring (backward compat → auto DE = L × I)
        'likelihood' => [
            'likelihood', 'classic_likelihood', 'classic likelihood', 'inherent likelihood',
            'khả năng xảy ra', 'khả năng xảy ra ban đầu', 'Khả năng xảy ra ban đầu',
        ],
        'impact' => [
            'impact', 'classic_impact', 'classic impact', 'inherent impact',
            'mức độ tác động', 'mức độ tác động ban đầu', 'Mức độ tác động ban đầu',
        ],
        
        // Threat Catalog
        'threat_catalog' => ['threat_catalog', 'threat_catalog_mapping', 'danh mục mối nguy', 'Danh mục Mối nguy'],
        
        // Risk Catalog
        'risk_catalog' => ['risk_catalog', 'risk_catalog_mapping', 'danh mục rủi ro', 'Danh mục Rủi ro'],
        
        // Source
        'source' => ['source', 'risk source', 'nguồn gốc rủi ro', 'Nguồn gốc Rủi ro'],
        
        // Category
        'category' => ['category', 'risk category', 'nhóm rủi ro', 'Nhóm Rủi ro'],
        
        // Location
        'location' => ['location', 'site', 'nơi/địa điểm', 'nơi địa điểm', 'Nơi/Địa Điểm'],
        
        // Owner
        'owner' => ['owner', 'risk owner', 'chủ sở hữu rủi ro', 'Chủ sở hữu Rủi ro'],

        // Mitigation Owner
        'mitigation_owner' => [
            'mitigation_owner', 'current mitigation owner',
            'chịu trách nhiệm giảm thiểu', '20. chịu trách nhiệm giảm thiểu',
            'quản lý của chủ sở hữu rủi ro', 'Quản lý của chủ sở hữu Rủi ro', 'Chịu trách nhiệm giảm thiểu',
        ],

        // Mitigation Team
        'mitigation_team' => [
            'mitigation_team', 'current mitigation team',
            'nhóm thực hiện', '21. nhóm thực hiện', 'Nhóm thực hiện',
        ],

        'target_mitigation_team' => [
            'target_mitigation_team', 'target mitigation team', 'target treatment team',
            'nhóm xử lý mục tiêu', 'nhóm giảm thiểu mục tiêu',
        ],

        'target_mitigation_owner' => [
            'target_mitigation_owner', 'target mitigation owner', 'target treatment owner',
            'chủ sở hữu xử lý mục tiêu', 'người phụ trách xử lý mục tiêu',
        ],

        // Additional Stakeholders
        'additional_stakeholders' => [
            'additional_stakeholders', 'additional stakeholders',
            'các bên liên quan khác', 'Các bên liên quan khác',
        ],
        
        // Confidentiality Impact (CIA)
        'confidentiality_impact' => ['confidentiality_impact', 'confidentiality', 'tính bảo mật', 'cia: confidentiality', 'Tính bảo mật'],
        
        // Integrity Impact (CIA)
        'integrity_impact' => ['integrity_impact', 'integrity', 'tính toàn vẹn', 'cia: integrity', 'Tính toàn vẹn'],
        
        // Availability Impact (CIA)
        'availability_impact' => ['availability_impact', 'availability', 'tính sẵn sàng', 'cia: availability', 'Tính sẵn sàng'],
        
        // Regulation (a.k.a. Control Regulation)
        'regulation' => [
            'regulation', 'control regulation', 'control_regulation', 'Control Regulation',
            'nguyên tắc kiểm soát', 'Nguyên tắc Kiểm soát', 'quy định kiểm soát', 'Quy định Kiểm soát',
        ],
        
        // Control Number
        'control_number' => ['control_number', 'nguyên tắc kiểm soát', 'số kiểm soát', 'Số kiểm soát'],
        
        // Notes
        'notes' => [
            'notes', 'comments', 'additional notes',
            'các ghi chép thêm', 'ghi chép thêm', 'Các ghi chép thêm',
        ],

        // Legacy current/target L/I (backward compat; prefer ce_current / ce_target)
        'current_likelihood' => [
            'current_likelihood', 'current likelihood', '9. current likelihood',
            'current_l', 'current l',
            'khả năng xảy ra hiện tại', 'Khả năng xảy ra hiện tại',
        ],
        'current_impact' => [
            'current_impact', 'current impact', '10. current impact',
            'current_i', 'current i',
            'mức độ tác động hiện tại', 'Mức độ tác động hiện tại',
        ],

        // Current Solution
        'current_solution' => [
            'current_solution', 'current solution',
            'giải pháp hiện tại', '8. giải pháp hiện tại', 'Giải pháp hiện tại',
        ],
        
        // Planning Strategy
        'planning_strategy' => ['planning_strategy', 'chiến lược hoạch định', '12. chiến lược hoạch định', 'Chiến lược hoạch định'],
        'treatment_strategy' => [
            'treatment_strategy', 'treatment strategy', 'target treatment strategy',
            'strategy', 'chiến lược xử lý',
            'mitigate', 'avoid', 'transfer', 'accept',
        ],

        'planning_date' => [
            'planning_date', 'target plan', 'planning date', 'ngày hoạch định',
        ],

        // Legacy target L/I (backward compat)
        'target_likelihood' => [
            'target_likelihood', 'target likelihood', 'residual_likelihood',
            'target_l', 'target l',
            '15. residual likelihood', 'khả năng xảy ra còn lại', 'Khả năng xảy ra còn lại',
        ],
        'target_impact' => [
            'target_impact', 'target impact', 'residual_impact',
            'target_i', 'target i',
            '16. residual impact', 'mức độ tác động còn lại', 'Mức độ tác động còn lại',
        ],
        
        // Security Requirements
        'security_requirements' => [
            'security_requirements', 'security requirements',
            'target plan', 'target_plan',
            'yêu cầu an ninh', '13. yêu cầu an ninh', 'Yêu cầu an ninh',
        ],

        // Security Recommendations
        'security_recommendations' => [
            'security_recommendations', 'security recommendations',
            'target solution', 'target_solution',
            'khuyến nghị về an ninh', '14. khuyến nghị về an ninh', 'Khuyến nghị về an ninh',
        ],

        // OCE current — stored as effectiveness_*; Excel CE_* treated as OCE (legacy-compatible)
        'ce_likelihood' => [
            'oce_likelihood', 'oce likelihood', 'oce_l', 'oce l',
            'operational effectiveness likelihood', 'operational effectiveness l',
            'ce_likelihood', 'ce likelihood', 'ce current likelihood', 'current ce likelihood',
            'control effectiveness likelihood', 'operating ce likelihood',
            'hiệu quả kiểm soát khả năng', 'hiệu quả kiểm soát (khả năng)', 'ce khả năng hiện tại',
            'ce_percent_l', 'ce percent likelihood', 'ce_l', 'ce l',
            'ce_cur_l', 'ce current l', 'ce current likelihood percent',
        ],
        // Explicit oce_* field keys (CE import helper detection) — same Excel headers
        'oce_l' => [
            'oce_l', 'oce l', 'oce_likelihood', 'oce likelihood',
        ],
        'ce_impact' => [
            'oce_impact', 'oce impact', 'oce_i', 'oce i',
            'operational effectiveness impact', 'operational effectiveness i',
            'ce_impact', 'ce impact', 'ce current impact', 'current ce impact',
            'control effectiveness impact', 'operating ce impact',
            'hiệu quả kiểm soát tác động', 'hiệu quả kiểm soát (tác động)', 'ce tác động hiện tại',
            'ce_percent_i', 'ce percent impact', 'ce_i', 'ce i',
            'ce_cur_i', 'ce current i', 'ce current impact percent',
        ],
        'oce_i' => [
            'oce_i', 'oce i', 'oce_impact', 'oce impact',
        ],
        'ce_level' => [
            'ce_level', 'ce level', 'ce (mức)', 'control effectiveness level',
            'mức hiệu quả kiểm soát', 'hiệu quả kiểm soát',
        ],
        'ce_level_l' => ['ce_level_l', 'ce level likelihood', 'ce l (mức)', 'mức ce khả năng'],
        'ce_level_i' => ['ce_level_i', 'ce level impact', 'mức ce tác động'],
        'ce_target_likelihood' => [
            'oce_target_likelihood', 'oce target likelihood', 'oce_target_l', 'oce target l',
            'ce_target_likelihood', 'ce target likelihood', 'target ce likelihood',
            'planned ce likelihood', 'ce planned likelihood', 'residual ce likelihood',
            'hiệu quả kiểm soát mục tiêu khả năng', 'ce mục tiêu khả năng', 'ce khả năng mục tiêu',
            'ce_target_l', 'ce target l', 'target ce l', 'target_ce_l',
            'ce_tgt_l', 'ce tgt l', 'ce target likelihood percent',
        ],
        'target_ce_l' => [
            'target_ce_l', 'target ce l', 'ce_target_l', 'oce_target_l',
        ],
        'ce_target_impact' => [
            'oce_target_impact', 'oce target impact', 'oce_target_i', 'oce target i',
            'ce_target_impact', 'ce target impact', 'target ce impact',
            'planned ce impact', 'ce planned impact', 'residual ce impact',
            'hiệu quả kiểm soát mục tiêu tác động', 'ce mục tiêu tác động', 'ce tác động mục tiêu',
            'ce_target_i', 'ce target i', 'target ce i', 'target_ce_i',
            'ce_tgt_i', 'ce tgt i', 'ce target impact percent',
        ],
        'target_ce_i' => [
            'target_ce_i', 'target ce i', 'ce_target_i', 'oce_target_i',
        ],
    ];
    
    /**
     * Normalize user-submitted mapping to field => Excel column header strings
     *
     * @param array $mapping User mapping (field => column header or legacy alias array)
     * @param array $headers Available file headers
     * @return array Normalized mapping
     */
    public static function normalizeUserMapping($mapping, $headers) {
        if (empty($mapping) || !is_array($mapping)) {
            return self::autoGenerateMapping($headers);
        }

        $normalized = [];
        $header_lookup = [];
        foreach ($headers as $header) {
            $header_lookup[self::normalizeHeader($header)] = $header;
        }

        foreach ($mapping as $field_name => $column_spec) {
            if (is_array($column_spec)) {
                foreach ($column_spec as $column_name) {
                    $key = self::normalizeHeader($column_name);
                    if (isset($header_lookup[$key])) {
                        $normalized[$field_name] = $header_lookup[$key];
                        break;
                    }
                }
                continue;
            }

            $column_header = trim((string)$column_spec);
            if ($column_header === '') {
                continue;
            }

            $key = self::normalizeHeader($column_header);
            if (isset($header_lookup[$key])) {
                $normalized[$field_name] = $header_lookup[$key];
            }
        }

        if (empty($normalized)) {
            return self::autoGenerateMapping($headers);
        }

        return $normalized;
    }

    /**
     * Validate user mapping against file headers and required fields
     *
     * @param array $mapping User mapping (field => column header)
     * @param array $headers Available headers
     * @param array $required_fields Required system field names
     * @return array Validation result
     */
    public static function validateUserMapping($mapping, $headers, $required_fields = ['subject']) {
        $result = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];

        $header_validation = self::validateHeadersList($headers);
        if (!$header_validation['valid']) {
            $result['valid'] = false;
            $result['errors'] = array_merge($result['errors'], $header_validation['errors']);
            return $result;
        }

        $normalized_mapping = self::normalizeUserMapping($mapping, $headers);
        $header_lookup = [];
        foreach ($headers as $header) {
            $header_lookup[self::normalizeHeader($header)] = $header;
        }

        foreach ($required_fields as $field) {
            if (empty($normalized_mapping[$field])) {
                $result['valid'] = false;
                $result['errors'][] = "Required field '{$field}' must be mapped to a column";
            }
        }

        $used_columns = [];
        foreach ($normalized_mapping as $field => $column_header) {
            $key = self::normalizeHeader($column_header);
            if (!isset($header_lookup[$key])) {
                $result['valid'] = false;
                $result['errors'][] = "Field '{$field}' maps to unknown column '{$column_header}'";
                continue;
            }

            if (isset($used_columns[$key])) {
                $result['warnings'][] = "Column '{$column_header}' is mapped to multiple fields ({$used_columns[$key]} and {$field})";
            } else {
                $used_columns[$key] = $field;
            }
        }

        return $result;
    }

    /**
     * Validate column headers (delegates to FileParser when available)
     *
     * @param array $headers Column headers
     * @return array Validation result
     */
    public static function validateHeadersList($headers) {
        if (class_exists('FileParser') && method_exists('FileParser', 'validateHeaders')) {
            return FileParser::validateHeaders($headers);
        }

        $result = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];

        if (empty($headers)) {
            $result['valid'] = false;
            $result['errors'][] = 'No column headers found';
        }

        return $result;
    }

    /**
     * Map a single row according to mapping configuration
     * 
     * @param array $row Raw row data from file parser
     * @param array $mapping Mapping configuration (field_name => column_name or array of column names)
     * @param array $headers Available headers from file
     * 
     * @return array Mapped row data
     *   - 'mapped': array of mapped fields
     *   - 'unmapped': array of unmapped columns
     *   - 'missing': array of required fields that are missing
     */
    public static function mapRow($row, $mapping, $headers) {
        $result = [
            'mapped' => [],
            'unmapped' => [],
            'missing' => []
        ];
        
        // Normalize headers for matching
        $normalized_headers = array_map(function($header) {
            return self::normalizeHeader($header);
        }, $headers);
        
        // Create header to original name mapping
        $header_map = array_combine($normalized_headers, $headers);
        
        // Map each field in the mapping configuration
        foreach ($mapping as $field_name => $column_spec) {
            $value = null;
            $matched_column = null;
            
            // If column_spec is a string, use it directly
            if (is_string($column_spec)) {
                $normalized_column = self::normalizeHeader($column_spec);
                if (isset($header_map[$normalized_column])) {
                    $original_header = $header_map[$normalized_column];
                    $value = isset($row[$original_header]) ? $row[$original_header] : '';
                    $matched_column = $original_header;
                }
            }
            // If column_spec is an array, try each possible name
            elseif (is_array($column_spec)) {
                foreach ($column_spec as $column_name) {
                    $normalized_column = self::normalizeHeader($column_name);
                    if (isset($header_map[$normalized_column])) {
                        $original_header = $header_map[$normalized_column];
                        $value = isset($row[$original_header]) ? $row[$original_header] : '';
                        $matched_column = $original_header;
                        break;
                    }
                }
            }
            
            
            // Store mapped value
            $result['mapped'][$field_name] = $value !== null ? $value : '';
        }
        
        // Find unmapped columns
        $mapped_columns = [];
        foreach ($mapping as $field_name => $column_spec) {
            if (is_string($column_spec)) {
                $mapped_columns[] = self::normalizeHeader($column_spec);
            } elseif (is_array($column_spec)) {
                $mapped_columns = array_merge($mapped_columns, array_map([self::class, 'normalizeHeader'], $column_spec));
            }
        }
        
        foreach ($normalized_headers as $normalized_header) {
            if (!in_array($normalized_header, $mapped_columns)) {
                $result['unmapped'][] = $header_map[$normalized_header];
            }
        }
        
        return $result;
    }
    
    /**
     * Map multiple rows
     * 
     * @param array $rows Array of row data
     * @param array $mapping Mapping configuration
     * @param array $headers Available headers
     * 
     * @return array Mapping results
     *   - 'mapped_rows': array of mapped rows
     *   - 'unmapped_columns': array of unmapped column names
     *   - 'missing_fields': array of fields that could not be mapped
     */
    public static function mapRows($rows, $mapping, $headers) {
        $result = [
            'mapped_rows' => [],
            'unmapped_columns' => [],
            'missing_fields' => []
        ];
        
        $all_unmapped = [];
        $all_missing = [];
        
        foreach ($rows as $index => $row) {
            $mapped = self::mapRow($row, $mapping, $headers);
            $result['mapped_rows'][$index] = $mapped['mapped'];
            
            // Collect unmapped columns (first row only)
            if ($index === 0) {
                $result['unmapped_columns'] = $mapped['unmapped'];
            }
            
            // Collect missing fields
            foreach ($mapped['mapped'] as $field => $value) {
                if ($value === '' && !in_array($field, $all_missing)) {
                    $all_missing[] = $field;
                }
            }
        }
        
        $result['missing_fields'] = $all_missing;
        
        return $result;
    }
    
    /**
     * Auto-generate mapping from headers
     * 
     * @param array $headers File headers
     * @param array $available_fields Available system fields
     * 
     * @return array Auto-generated mapping
     */
    public static function autoGenerateMapping($headers, $available_fields = null) {
        if ($available_fields === null) {
            $available_fields = array_keys(self::DEFAULT_MAPPING);
        }
        
        $mapping = [];
        $normalized_headers = array_map(function($header) {
            return self::normalizeHeader($header);
        }, $headers);
        
        $header_map = array_combine($normalized_headers, $headers);
        
        foreach ($available_fields as $field) {
            if (isset(self::DEFAULT_MAPPING[$field])) {
                $possible_names = self::DEFAULT_MAPPING[$field];
                
                foreach ($possible_names as $name) {
                    $normalized_name = self::normalizeHeader($name);
                    if (isset($header_map[$normalized_name])) {
                        $mapping[$field] = $header_map[$normalized_name];
                        break;
                    }
                }
            }
        }
        
        return $mapping;
    }
    
    /**
     * Validate mapping configuration
     * 
     * @param array $mapping Mapping configuration
     * @param array $headers Available headers
     * 
     * @return array Validation result
     *   - 'valid': bool
     *   - 'errors': array of error messages
     *   - 'warnings': array of warning messages
     */
    public static function validateMapping($mapping, $headers) {
        $result = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];
        
        $normalized_headers = array_map(function($header) {
            return self::normalizeHeader($header);
        }, $headers);
        
        $header_map = array_flip($normalized_headers);
        
        foreach ($mapping as $field => $column_spec) {
            $found = false;
            
            if (is_string($column_spec)) {
                $normalized_column = self::normalizeHeader($column_spec);
                $found = isset($header_map[$normalized_column]);
            } elseif (is_array($column_spec)) {
                foreach ($column_spec as $column_name) {
                    $normalized_column = self::normalizeHeader($column_name);
                    if (isset($header_map[$normalized_column])) {
                        $found = true;
                        break;
                    }
                }
            }
            
            if (!$found) {
                $result['warnings'][] = "Field '{$field}' maps to column(s) not found in file";
            }
        }
        
        return $result;
    }
    
    /**
     * Normalize header name for matching
     * 
     * @param string $header Header name
     * @return string Normalized header
     */
    private static function normalizeHeader($header) {
        $header = trim((string)$header);
        $header = mb_strtolower($header);
        $header = str_replace(':', ' ', $header);
        $header = preg_replace('/\s+/u', ' ', $header);
        $header = trim($header);
        return $header;
    }
    
    /**
     * Get default mapping for a specific field
     * 
     * @param string $field Field name
     * @return array|null Array of possible column names or null
     */
    public static function getDefaultMappingForField($field) {
        return self::DEFAULT_MAPPING[$field] ?? null;
    }
    
    /**
     * Get all available default mappings
     * 
     * @return array All default mappings
     */
    public static function getAllDefaultMappings() {
        return self::DEFAULT_MAPPING;
    }
}
