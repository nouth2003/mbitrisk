<?php

require_once(realpath(__DIR__ . '/../risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * ImportService - Risk Import Service Layer
 * 
 * Orchestrates the complete import flow:
 * 1. File parsing
 * 2. Field mapping
 * 3. Data validation
 * 4. Data transformation
 * 5. Preview generation (NO DB writes)
 * 6. Actual import (with DB writes - future step)
 * 
 * @package SimpleRisk
 * @subpackage Import
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

require_once(realpath(__DIR__ . '/FileParser.php'));
require_once(realpath(__DIR__ . '/MappingEngine.php'));
require_once(realpath(__DIR__ . '/ValidationEngine.php'));
require_once(realpath(__DIR__ . '/TransformationEngine.php'));
require_once(realpath(__DIR__ . '/RiskModelEngine.php'));

class ImportService {
    
    /**
     * Import result status constants
     */
    const STATUS_SUCCESS = 'success';
    const STATUS_PARTIAL = 'partial';
    const STATUS_FAILED = 'failed';
    const STATUS_PREVIEW = 'preview';

    /** Session key for staged upload between wizard steps */
    const UPLOAD_SESSION_KEY = 'import_risk_upload';

    /** Session key for preview metadata (payload stored on disk) */
    const PREVIEW_SESSION_KEY = 'import_preview_data';

    /** Session key for failed-row report (CSV download after import) */
    const FAILED_REPORT_SESSION_KEY = 'import_risk_failed_report';

    /** Session key for updated-row report (CSV download after import) */
    const UPDATED_REPORT_SESSION_KEY = 'import_risk_updated_report';

    /** Session timeout for staged uploads (30 minutes) */
    const UPLOAD_SESSION_TIMEOUT = 1800;

    /** Preview metadata / payload timeout (30 minutes) */
    const PREVIEW_SESSION_TIMEOUT = 1800;

    /**
     * Persistent directory for staged import uploads and preview payloads.
     * Uses app tmp/ (bind-mounted in Docker) instead of OS temp which may be ephemeral.
     */
    private static function getImportStagingDir(): string
    {
        $base = realpath(__DIR__ . '/../..');
        if ($base === false) {
            $base = dirname(__DIR__, 2);
        }
        $dir = $base . '/tmp/import_staging';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\n");
        }

        return $dir;
    }

    /**
     * Persist preview payload to disk; keep only a small token in $_SESSION.
     *
     * @param array<string, mixed> $payload
     */
    private static function persistPreviewPayload(array $payload): void
    {
        self::clearPreviewData();

        $token = bin2hex(random_bytes(16));
        $payload['timestamp'] = time();
        $path = self::getImportStagingDir() . '/preview_' . $token . '.json';

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return;
        }
        if (@file_put_contents($path, $encoded) === false) {
            // Fallback when staging dir is not writable (small payloads only)
            if (strlen($encoded) < 512000) {
                $_SESSION[self::PREVIEW_SESSION_KEY] = $payload;
            }
            return;
        }

        $_SESSION[self::PREVIEW_SESSION_KEY] = [
            'token' => $token,
            'file_path' => $payload['file_path'] ?? '',
            'file_name' => $payload['file_name'] ?? '',
            'mapping' => $payload['mapping'] ?? [],
            'config' => $payload['config'] ?? [],
            'timestamp' => $payload['timestamp'],
        ];
    }

    /** Legacy import columns still auto-detected from headers (not shown in mapping UI) */
    const LEGACY_AUTO_MAP_FIELDS = [
        'external_id',
        'reference_id',
        'likelihood',
        'impact',
        'current_likelihood',
        'current_impact',
        'target_likelihood',
        'target_impact',
        'treatment_strategy',
        'ce_level',
        'ce_level_l',
        'ce_level_i',
        'oce_l',
        'oce_i',
        'target_ce_l',
        'target_ce_i',
    ];

    /** Fields shown in the preview results table */
    const PREVIEW_DISPLAY_FIELDS = [
        'subject',
        'team',
        'control_name',
        'de',
        'design_effectiveness',
        'ce_likelihood',
        'ce_impact',
        'ce_current',
        'ce_target_likelihood',
        'ce_target_impact',
        'ce_target',
        'current_likelihood',
        'current_impact',
        'target_likelihood',
        'target_impact',
        'treatment_strategy',
        'residual_risk',
    ];

    /**
     * System fields available for column mapping
     *
     * @return array<string, array{label: string, required: bool, group: string, description?: string}>
     */
    public static function getSystemFields() {
        return [
            'prefix_code' => ['label' => 'Prefix Code', 'required' => false, 'group' => 'core'],
            'status' => ['label' => 'Status', 'required' => false, 'group' => 'core'],
            'approval_status' => [
                'label' => 'Approval Status',
                'required' => false,
                'group' => 'core',
                'description' => 'Workflow approval state (pending, approved, rejected, draft). Defaults to Pending Approval on import.',
            ],
            'subject' => ['label' => 'Subject', 'required' => true, 'group' => 'core', 'description' => 'Risk title (required)'],
            'external_id' => [
                'label' => 'External ID (re-import key)',
                'required' => false,
                'group' => 'core',
                'description' => 'Stable unique key for UPSERT on re-import. Without this (or reference_id), every re-import creates duplicate risks.',
            ],
            'reference_id' => [
                'label' => 'Reference ID',
                'required' => false,
                'group' => 'core',
                'description' => 'Legacy/external reference; used as re-import key when external_id is empty.',
            ],
            'assessment' => ['label' => 'Assessment', 'required' => false, 'group' => 'core'],
            'affected_assets' => ['label' => 'Affected Assets', 'required' => false, 'group' => 'core'],
            'team' => ['label' => 'Team', 'required' => false, 'group' => 'assignment'],
            'owner' => ['label' => 'Owner', 'required' => false, 'group' => 'assignment'],
            'mitigation_owner' => ['label' => 'Mitigation Owner', 'required' => false, 'group' => 'assignment'],
            'additional_stakeholders' => ['label' => 'Additional Stakeholders', 'required' => false, 'group' => 'assignment'],
            'mitigation_team' => ['label' => 'Mitigation Team', 'required' => false, 'group' => 'assignment'],
            'target_mitigation_team' => [
                'label' => 'Target Mitigation Team',
                'required' => false,
                'group' => 'assignment',
                'description' => 'Team responsible for target treatment plan',
            ],
            'target_mitigation_owner' => [
                'label' => 'Target Mitigation Owner',
                'required' => false,
                'group' => 'assignment',
                'description' => 'Owner responsible for target treatment (defaults to current mitigation owner when omitted)',
            ],
            'de' => [
                'label' => 'Direct Exposure (inherent risk)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Inherent risk score (>= 0). Legacy: likelihood × impact. Not the same as Control Design Effectiveness.',
            ],
            'design_effectiveness' => [
                'label' => 'Design Effectiveness (DE)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Optional control Design Effectiveness (0–1 or %). Stored once on the global control definition; CE is computed at runtime from DE + OCE.',
            ],
            'design_effectiveness_l' => [
                'label' => 'Design Effectiveness (L)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Optional design effectiveness on likelihood axis (future-ready).',
            ],
            'design_effectiveness_i' => [
                'label' => 'Design Effectiveness (I)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Optional design effectiveness on impact axis (future-ready).',
            ],
            'control_name' => [
                'label' => 'Control Name (definition)',
                'required' => false,
                'group' => 'mitigation',
                'description' => 'Match or create a global control definition by name. Reused across risks; DE lives on the definition, OCE on the risk instance.',
            ],
            'control_definition_id' => [
                'label' => 'Control Definition ID',
                'required' => false,
                'group' => 'mitigation',
                'description' => 'Explicit framework control / definition id (skips name match when set).',
            ],
            'likelihood' => [
                'label' => 'Inherent Likelihood',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Classic inherent likelihood (e.g. Cao, Trung bình, or 1–5)',
            ],
            'impact' => [
                'label' => 'Inherent Impact',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Classic inherent impact (e.g. Cao, Trung bình, or 1–5)',
            ],
            'current_likelihood' => [
                'label' => 'Current Likelihood',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Current risk likelihood (1–5 or qualitative label)',
            ],
            'current_impact' => [
                'label' => 'Current Impact',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Current risk impact (1–5 or qualitative label)',
            ],
            'target_likelihood' => [
                'label' => 'Target Likelihood',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Target/residual likelihood (1–5 or qualitative label)',
            ],
            'target_impact' => [
                'label' => 'Target Impact',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Target/residual impact (1–5 or qualitative label)',
            ],
            'ce_likelihood' => [
                'label' => 'OCE Likelihood (current)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Operational Effectiveness on likelihood (0–1, %, or qualitative). Legacy Excel "CE Likelihood" maps here. Final CE is computed at runtime with Design Effectiveness.',
            ],
            'oce_l' => [
                'label' => 'OCE_L (alias)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Alias for ce_likelihood — CE-based import detection field',
            ],
            'ce_impact' => [
                'label' => 'OCE Impact (current)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Operational Effectiveness on impact (0–1, %, or qualitative). Legacy Excel "CE Impact" maps here. Final CE is computed at runtime with Design Effectiveness.',
            ],
            'oce_i' => [
                'label' => 'OCE_I (alias)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Alias for ce_impact — CE-based import detection field',
            ],
            'ce_current' => [
                'label' => 'OCE Current (scalar)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Scalar current OCE — syncs both L/I when L/I columns are absent',
            ],
            'ce_target_likelihood' => [
                'label' => 'OCE Target Likelihood',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Planned/target OCE on likelihood axis (maps to ce_planned in UI)',
            ],
            'target_ce_l' => [
                'label' => 'Target CE_L (alias)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Alias for ce_target_likelihood',
            ],
            'ce_target_impact' => [
                'label' => 'OCE Target Impact',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Planned/target OCE on impact axis (maps to ce_planned in UI)',
            ],
            'target_ce_i' => [
                'label' => 'Target CE_I (alias)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Alias for ce_target_impact',
            ],
            'ce_target' => [
                'label' => 'OCE Target (scalar)',
                'required' => false,
                'group' => 'quantitative',
                'description' => 'Scalar target OCE — syncs both target L/I when absent',
            ],
            'confidentiality_impact' => ['label' => 'Confidentiality Impact', 'required' => false, 'group' => 'scoring'],
            'integrity_impact' => ['label' => 'Integrity Impact', 'required' => false, 'group' => 'scoring'],
            'availability_impact' => ['label' => 'Availability Impact', 'required' => false, 'group' => 'scoring'],
            'threat_catalog' => ['label' => 'Threat Catalog', 'required' => false, 'group' => 'catalog'],
            'risk_catalog' => ['label' => 'Risk Catalog', 'required' => false, 'group' => 'catalog'],
            'source' => ['label' => 'Source', 'required' => false, 'group' => 'catalog'],
            'category' => ['label' => 'Category', 'required' => false, 'group' => 'catalog'],
            'location' => ['label' => 'Location', 'required' => false, 'group' => 'catalog'],
            'regulation' => ['label' => 'Regulation', 'required' => false, 'group' => 'catalog'],
            'control_number' => ['label' => 'Control Number', 'required' => false, 'group' => 'catalog'],
            'notes' => ['label' => 'Notes', 'required' => false, 'group' => 'catalog'],
            'current_solution' => ['label' => 'Current Solution', 'required' => false, 'group' => 'mitigation'],
            'planning_strategy' => ['label' => 'Planning Strategy', 'required' => false, 'group' => 'mitigation'],
            'treatment_strategy' => [
                'label' => 'Treatment Strategy',
                'required' => false,
                'group' => 'mitigation',
                'description' => 'mitigate | avoid | transfer | accept (execution authority for target L/I)',
            ],
            'security_requirements' => ['label' => 'Security Requirements', 'required' => false, 'group' => 'mitigation'],
            'security_recommendations' => ['label' => 'Security Recommendations', 'required' => false, 'group' => 'mitigation'],
            'planning_date' => [
                'label' => 'Planning Date',
                'required' => false,
                'group' => 'mitigation',
                'description' => 'Target mitigation planning date (e.g. 31/12/2024)',
            ],
        ];
    }

    /**
     * Get required system field names for mapping validation
     *
     * @return array<int, string>
     */
    public static function getRequiredSystemFields() {
        $required = [];
        foreach (self::getSystemFields() as $field => $meta) {
            if (!empty($meta['required'])) {
                $required[] = $field;
            }
        }
        return $required;
    }

    /**
     * Read column headers from an uploaded import file
     *
     * @param string $file_path Path to uploaded file
     * @param string|null $file_name Original filename
     * @param int $header_row Header row index (0-based)
     * @return array Header read result
     */
    public static function readFileHeaders($file_path, $file_name = null, $header_row = 0) {
        return FileParser::readHeaders($file_path, [
            'file_name' => $file_name,
            'header_row' => $header_row
        ]);
    }

    /**
     * Store uploaded file in a temp location for multi-step import wizard
     *
     * @param string $tmp_path Uploaded temp file path
     * @param string $file_name Original filename
     * @return array Store result
     */
    public static function storeUploadedFile($tmp_path, $file_name) {
        $result = [
            'success' => false,
            'errors' => []
        ];

        self::clearUploadSession();

        $extension = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
        $safe_name = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($file_name));
        $dest = self::getImportStagingDir() . '/upload_' . bin2hex(random_bytes(8)) . '_' . $safe_name;

        if (!@copy($tmp_path, $dest)) {
            $result['errors'][] = 'Failed to store uploaded file for processing';
            return $result;
        }

        $_SESSION[self::UPLOAD_SESSION_KEY] = [
            'file_path' => $dest,
            'file_name' => $file_name,
            'extension' => $extension,
            'timestamp' => time()
        ];

        $result['success'] = true;
        return $result;
    }

    /**
     * Get staged upload session data
     *
     * @return array|null Upload session or null if missing/expired
     */
    public static function getUploadSession() {
        if (!isset($_SESSION[self::UPLOAD_SESSION_KEY])) {
            return null;
        }

        $session = $_SESSION[self::UPLOAD_SESSION_KEY];
        if (time() - ($session['timestamp'] ?? 0) > self::UPLOAD_SESSION_TIMEOUT) {
            self::clearUploadSessionOnly();
            return null;
        }

        if (empty($session['file_path']) || !file_exists($session['file_path'])) {
            unset($_SESSION[self::UPLOAD_SESSION_KEY]);
            return null;
        }

        return $session;
    }

    /**
     * Update staged upload session with mapping and options
     *
     * @param array $data Session data to merge
     */
    public static function updateUploadSession(array $data) {
        if (!isset($_SESSION[self::UPLOAD_SESSION_KEY])) {
            return;
        }

        $_SESSION[self::UPLOAD_SESSION_KEY] = array_merge(
            $_SESSION[self::UPLOAD_SESSION_KEY],
            $data,
            ['timestamp' => time()]
        );
    }

    /**
     * Clear staged upload file/session only (keeps preview payload for import step).
     */
    public static function clearUploadSessionOnly() {
        if (isset($_SESSION[self::UPLOAD_SESSION_KEY]['file_path'])) {
            $file_path = $_SESSION[self::UPLOAD_SESSION_KEY]['file_path'];
            if (is_string($file_path) && file_exists($file_path)) {
                @unlink($file_path);
            }
        }

        unset($_SESSION[self::UPLOAD_SESSION_KEY]);
    }

    /**
     * Clear staged upload session and temp file
     */
    public static function clearUploadSession() {
        self::clearUploadSessionOnly();
        self::clearPreviewData();
    }

    /**
     * Resolve mapping configuration for import processing
     *
     * Supports user mapping (field => Excel column header), legacy alias arrays,
     * and auto-detection from headers when mapping is empty.
     *
     * @param array|null $mapping User mapping
     * @param array $headers File headers
     * @return array Resolved mapping (field => column header string)
     */
    public static function resolveMapping($mapping, $headers) {
        if (empty($headers)) {
            return is_array($mapping) ? $mapping : MappingEngine::DEFAULT_MAPPING;
        }

        $auto_fields = array_values(array_unique(array_merge(
            array_keys(self::getSystemFields()),
            self::LEGACY_AUTO_MAP_FIELDS
        )));
        $auto_mapping = MappingEngine::autoGenerateMapping($headers, $auto_fields);

        if (empty($mapping)) {
            return $auto_mapping;
        }

        $user_mapping = MappingEngine::normalizeUserMapping($mapping, $headers);

        // Keep user choices; auto-fill scoring/legacy columns omitted from the mapping UI
        foreach ($auto_mapping as $field => $column) {
            if ($column === '' || $column === null) {
                continue;
            }
            if (!isset($user_mapping[$field]) || $user_mapping[$field] === '' || $user_mapping[$field] === null) {
                $user_mapping[$field] = $column;
            }
        }

        return $user_mapping;
    }

    /**
     * Validate mapping configuration submitted by the user
     *
     * @param array $mapping User mapping
     * @param array $headers File headers
     * @return array Validation result
     */
    public static function validateUserMapping($mapping, $headers) {
        return MappingEngine::validateUserMapping(
            $mapping,
            $headers,
            self::getRequiredSystemFields()
        );
    }

    /**
     * Build default mapping for a file's headers (backward compatible auto-detect)
     *
     * @param array|null $headers File headers
     * @return array mapping[field_name] => Excel column header
     */
    public static function buildDefaultMappingForHeaders($headers = null) {
        if (!empty($headers) && is_array($headers)) {
            $fields = array_values(array_unique(array_merge(
                array_keys(self::getSystemFields()),
                self::LEGACY_AUTO_MAP_FIELDS
            )));
            return MappingEngine::autoGenerateMapping($headers, $fields);
        }

        return MappingEngine::DEFAULT_MAPPING;
    }

    /**
     * Excel row number (1-based) for a parsed data row index.
     *
     * @param int $dataIndex 0-based index in parsed data rows (after header)
     * @param int $headerRow 0-based header row index in the spreadsheet
     */
    public static function excelRowNumberFromDataIndex(int $dataIndex, int $headerRow = 0): int {
        return $headerRow + $dataIndex + 2;
    }

    /**
     * @param array<string, mixed> $row Transformed import row
     * @return array<string, mixed>
     */
    public static function initRowImportResult(int $dataIndex, array $row, int $headerRow = 0): array {
        $subject = trim((string) ($row['subject'] ?? ''));

        return [
            'row_number' => $dataIndex + 1,
            'excel_row_number' => self::excelRowNumberFromDataIndex($dataIndex, $headerRow),
            'subject' => $subject !== '' ? $subject : '(no subject)',
            'prefix_code' => trim((string) ($row['prefix_code'] ?? '')),
            'success' => false,
            'risk_id' => null,
            'risk_code' => null,
            'reimported' => false,
            'errors' => [],
            'warnings' => [],
        ];
    }

    /**
     * Persist failed import rows for CSV download on the results screen.
     *
     * @param array<int, array<string, mixed>> $failed_rows
     */
    public static function storeFailedReport(array $failed_rows, string $file_name = ''): void {
        $_SESSION[self::FAILED_REPORT_SESSION_KEY] = [
            'rows' => $failed_rows,
            'file_name' => $file_name,
            'timestamp' => time(),
        ];
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, file_name: string, timestamp: int}|null
     */
    public static function getFailedReport(): ?array {
        $report = $_SESSION[self::FAILED_REPORT_SESSION_KEY] ?? null;

        return is_array($report) && !empty($report['rows']) ? $report : null;
    }

    public static function clearFailedReport(): void {
        unset($_SESSION[self::FAILED_REPORT_SESSION_KEY]);
    }

    /**
     * Stream a CSV report of rows that failed to import.
     *
     * @param array<int, array<string, mixed>> $failed_rows
     */
    public static function sendFailedReportCsv(array $failed_rows, string $file_name = 'import'): void {
        $safe_name = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $file_name) ?: 'import';
        $download_name = 'import_failed_rows_' . $safe_name . '_' . date('Ymd_His') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $download_name . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        if ($out === false) {
            return;
        }

        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['Excel Row', 'Data Row', 'Prefix Code', 'Subject', 'Errors']);

        foreach ($failed_rows as $row) {
            fputcsv($out, [
                (int) ($row['excel_row_number'] ?? 0),
                (int) ($row['row_number'] ?? 0),
                (string) ($row['prefix_code'] ?? ''),
                (string) ($row['subject'] ?? ''),
                implode('; ', (array) ($row['errors'] ?? [])),
            ]);
        }

        fclose($out);
    }

    /**
     * Persist updated import rows for CSV download on the results screen.
     *
     * @param array<int, array<string, mixed>> $updated_rows
     */
    public static function storeUpdatedReport(array $updated_rows, string $file_name = ''): void {
        $_SESSION[self::UPDATED_REPORT_SESSION_KEY] = [
            'rows' => $updated_rows,
            'file_name' => $file_name,
            'timestamp' => time(),
        ];
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, file_name: string, timestamp: int}|null
     */
    public static function getUpdatedReport(): ?array {
        $report = $_SESSION[self::UPDATED_REPORT_SESSION_KEY] ?? null;

        return is_array($report) && !empty($report['rows']) ? $report : null;
    }

    public static function clearUpdatedReport(): void {
        unset($_SESSION[self::UPDATED_REPORT_SESSION_KEY]);
    }

    /**
     * Stream a CSV report of rows that updated existing risks.
     *
     * @param array<int, array<string, mixed>> $updated_rows
     */
    public static function sendUpdatedReportCsv(array $updated_rows, string $file_name = 'import'): void {
        $safe_name = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $file_name) ?: 'import';
        $download_name = 'import_updated_rows_' . $safe_name . '_' . date('Ymd_His') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $download_name . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        if ($out === false) {
            return;
        }

        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['Excel Row', 'Data Row', 'Prefix Code', 'Subject', 'Risk Code', 'Display ID', 'Matched Via']);

        foreach ($updated_rows as $row) {
            fputcsv($out, [
                (int) ($row['excel_row_number'] ?? 0),
                (int) ($row['row_number'] ?? 0),
                (string) ($row['prefix_code'] ?? ''),
                (string) ($row['subject'] ?? ''),
                (string) ($row['risk_code'] ?? ''),
                (int) ($row['display_id'] ?? 0),
                (string) ($row['upsert_method'] ?? ''),
            ]);
        }

        fclose($out);
    }
    
    /**
     * Process import with preview mode (NO DB writes)
     * 
     * @param string $file_path Path to uploaded file
     * @param array $config Import configuration
     *   - 'mapping': array - Field mapping configuration
     *   - 'header_row': int - Header row index (default: 0)
     *   - 'skip_empty_rows': bool - Skip empty rows (default: true)
     *   - 'strict_validation': bool - Fail on validation errors (default: false)
     *   - 'iso_validation': bool - Enable ISO validation (default: false)
     *   - 'preview_mode': bool - Preview only, no DB writes (default: true)
     * 
     * @return array Import result
     *   - 'status': string - success/partial/failed/preview
     *   - 'total_rows': int - Total rows processed
     *   - 'valid_rows': int - Rows that passed validation
     *   - 'invalid_rows': int - Rows that failed validation
     *   - 'preview_data': array - First N rows for preview
     *   - 'errors': array - Error messages
     *   - 'warnings': array - Warning messages
     *   - 'summary': array - Import summary statistics
     */
    public static function processImport($file_path, $config = [], $file_name = null) {
        $defaults = [
            'mapping' => MappingEngine::DEFAULT_MAPPING,
            'header_row' => 0,
            'skip_empty_rows' => true,
            'strict_validation' => false,
            'iso_validation' => false,
            'preview_mode' => true,
            'preview_limit' => 10
        ];
        
        $config = array_merge($defaults, $config);

        $result = [
            'status' => self::STATUS_PREVIEW,
            'total_rows' => 0,
            'valid_rows' => 0,
            'invalid_rows' => 0,
            'preview_data' => [],
            'errors' => [],
            'warnings' => [],
            'summary' => [],
            'mapping' => []
        ];
        
        try {
            // STEP 1: Parse file
            $parse_result = self::parseFile($file_path, $config, $file_name);
            if (!$parse_result['success']) {
                $result['status'] = self::STATUS_FAILED;
                $result['errors'] = $parse_result['errors'];
                return $result;
            }
            
            $parsed_data = $parse_result['data'];
            $result['total_rows'] = $parsed_data['total_rows'];

            // STEP 2: Resolve and validate mapping against file headers
            $resolved_mapping = self::resolveMapping($config['mapping'] ?? [], $parsed_data['headers']);
            $mapping_validation = self::validateUserMapping($resolved_mapping, $parsed_data['headers']);
            if (!$mapping_validation['valid']) {
                $result['status'] = self::STATUS_FAILED;
                $result['errors'] = $mapping_validation['errors'];
                return $result;
            }
            if (!empty($mapping_validation['warnings'])) {
                $result['warnings'] = array_merge($result['warnings'], $mapping_validation['warnings']);
            }
            $result['mapping'] = $resolved_mapping;
            $config['mapping'] = $resolved_mapping;
            
            // STEP 3: Map fields (rows are already associative arrays keyed by header)
            $mapped_data = self::mapFields($parsed_data['rows'], $resolved_mapping, $parsed_data['headers']);
            
            // Track unmapped columns
            if (!empty($mapped_data['unmapped_columns'])) {
                $result['warnings'][] = "Unmapped columns: " . implode(', ', $mapped_data['unmapped_columns']);
            }
            
            // STEP 3: Validate rows
            $validation_options = [
                'strict' => $config['strict_validation'],
                'iso_validation' => $config['iso_validation']
            ];
            
            $validation_result = ValidationEngine::validateRows($mapped_data['mapped_rows'], $validation_options);
            
            $result['valid_rows'] = $validation_result['valid_rows'];
            $result['invalid_rows'] = $validation_result['invalid_rows'];
            
            if (!empty($validation_result['all_errors'])) {
                $result['errors'] = array_slice($validation_result['all_errors'], 0, 50); // Limit errors
            }
            
            // STEP 4: Transform rows (for preview)
            $transformed_rows = [];
            $preview_count = 0;
            
            foreach ($mapped_data['mapped_rows'] as $index => $row) {
                // Get validation result for this row
                $row_valid = $validation_result['row_results'][$index]['valid'] ?? false;
                $row_errors = $validation_result['row_results'][$index]['errors'] ?? [];
                $row_warnings = $validation_result['row_results'][$index]['warnings'] ?? [];
                
                // Transform row (only for valid rows or if in preview mode)
                $transform_result = TransformationEngine::transformRow($row, ['strict' => false]);
                
                $transformed_row = $transform_result['transformed'];

                $helper_path = realpath(__DIR__ . '/../ce_import_helper.php');
                if ($helper_path && is_readable($helper_path)) {
                    require_once $helper_path;
                }
                $scoring_decision = self::decideImportScoringPipeline($transformed_row, $config);
                // Only treat as CE-owned when CE is actually valid (invalid CE in CE mode falls back to L/I).
                $is_ce_preview_row = ($scoring_decision['pipeline'] === 'CE' && !empty($scoring_decision['ce_valid']));
                $preview_pipeline = $is_ce_preview_row
                    ? 'CE'
                    : (($scoring_decision['scoring_mode'] === 'CE' && empty($scoring_decision['ce_valid']))
                        ? 'CE_FALLBACK_LI'
                        : $scoring_decision['pipeline']);

                if (!function_exists('risk_import_hybrid_validate_row')) {
                    require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
                }
                $hybrid_check = risk_import_hybrid_validate_row($transformed_row);
                // CE rows: LI hybrid failures are warnings only (CE pipeline owns scoring).
                if (!$hybrid_check['valid'] && !$is_ce_preview_row) {
                    $row_valid = false;
                    $preview_item_errors = array_merge($row_errors, $transform_result['errors'], $hybrid_check['errors']);
                    $preview_item_warnings = array_merge($row_warnings, $transform_result['warnings'], $hybrid_check['warnings']);
                } elseif (!$hybrid_check['valid'] && $is_ce_preview_row) {
                    $preview_item_errors = array_merge($row_errors, $transform_result['errors']);
                    $preview_item_warnings = array_merge(
                        $row_warnings,
                        $transform_result['warnings'],
                        $hybrid_check['warnings'],
                        array_map(
                            static fn($e) => 'CE row: ignored LI hybrid issue — ' . $e,
                            $hybrid_check['errors'] ?? []
                        )
                    );
                    if (!empty($scoring_decision['fallback_reason'])) {
                        $preview_item_warnings[] = 'scoring: ' . $scoring_decision['fallback_reason'];
                    }
                } else {
                    $preview_item_errors = array_merge($row_errors, $transform_result['errors']);
                    $preview_item_warnings = array_merge($row_warnings, $transform_result['warnings'], $hybrid_check['warnings']);
                }
                if ($hybrid_check['valid'] && is_array($hybrid_check['legs']) && !$is_ce_preview_row) {
                    $transformed_row['current_likelihood'] = $hybrid_check['legs']['current'][0];
                    $transformed_row['current_impact'] = $hybrid_check['legs']['current'][1];
                    $transformed_row['target_likelihood'] = $hybrid_check['legs']['target'][0];
                    $transformed_row['target_impact'] = $hybrid_check['legs']['target'][1];
                    $transformed_row['treatment_strategy'] = $hybrid_check['strategy'];
                }

                $preview_fields = self::PREVIEW_DISPLAY_FIELDS;
                $preview_transformed = [];
                foreach ($preview_fields as $field_name) {
                    if (array_key_exists($field_name, $transformed_row)) {
                        $preview_transformed[$field_name] = $transformed_row[$field_name];
                    }
                }
                // Include computed residual when not in display field list explicitly populated
                if (!isset($preview_transformed['residual_risk']) && isset($transformed_row['residual_risk'])) {
                    $preview_transformed['residual_risk'] = $transformed_row['residual_risk'];
                }

                $hybrid_ok_for_preview = $hybrid_check['valid'] || $is_ce_preview_row;
                
                // Build preview data
                $preview_item = [
                    'row_number' => $index + 1,
                    'excel_row_number' => self::excelRowNumberFromDataIndex(
                        $index,
                        (int) ($config['header_row'] ?? 0)
                    ),
                    'valid' => $row_valid && $transform_result['success'] && $hybrid_ok_for_preview,
                    'scoring_mode' => $scoring_decision['scoring_mode'],
                    'pipeline_used' => $preview_pipeline,
                    'ce_detected' => $scoring_decision['ce_detected'],
                    'ce_valid' => $scoring_decision['ce_valid'],
                    'original_data' => array_slice($row, 0, 5, true),
                    'transformed_data' => $preview_transformed,
                    'mapped_data' => array_intersect_key($row, array_flip(array_values($resolved_mapping))),
                    'errors' => $preview_item_errors,
                    'warnings' => $preview_item_warnings,
                ];
                
                $transformed_rows[] = $transformed_row;
                
                // Add to preview (limited)
                if ($preview_count < $config['preview_limit']) {
                    $result['preview_data'][] = $preview_item;
                    $preview_count++;
                }
            }
            
            // Determine status
            if ($result['invalid_rows'] === 0) {
                $result['status'] = self::STATUS_PREVIEW; // Ready for import
            } elseif ($result['valid_rows'] > 0) {
                $result['status'] = self::STATUS_PARTIAL; // Some rows valid
            } else {
                $result['status'] = self::STATUS_FAILED; // All rows invalid
            }
            
            // Build summary
            $result['summary'] = self::buildSummary($result, $config);
            
            // Always include transformed rows in result for import mode
            $result['transformed_rows'] = $transformed_rows;
            $result['validation_result'] = $validation_result;
            
            // Store transformed data for actual import (if preview mode)
            if ($config['preview_mode'] && $result['valid_rows'] > 0) {
                self::persistPreviewPayload([
                    'file_path' => $file_path,
                    'file_name' => $file_name,
                    'config' => $config,
                    'mapping' => $resolved_mapping,
                    'headers' => $parsed_data['headers'],
                    'transformed_rows' => $transformed_rows,
                    'validation_result' => $validation_result,
                ]);

                self::updateUploadSession([
                    'mapping' => $resolved_mapping,
                    'headers' => $parsed_data['headers'],
                    'strict_validation' => $config['strict_validation']
                ]);
            }
            
        } catch (Exception $e) {
            $result['status'] = self::STATUS_FAILED;
            $result['errors'][] = "Import processing failed: " . $e->getMessage();
        }
        
        return $result;
    }
    
    /**
     * Parse import file
     * 
     * @param string $file_path Path to file
     * @param array $config Configuration
     * @param string $file_name Original filename (optional)
     * @return array Parse result
     */
    private static function parseFile($file_path, $config, $file_name = null) {
        $result = [
            'success' => false,
            'data' => [],
            'errors' => []
        ];
        
        // Validate file first
        $validation = FileParser::validateFile($file_path, $file_name);
        if (!$validation['valid']) {
            $result['errors'] = $validation['errors'];
            return $result;
        }
        
        // Parse options
        $options = [
            'skip_empty_rows' => $config['skip_empty_rows'],
            'header_row' => $config['header_row']
        ];
        
        // Add file_name if provided (for uploaded temp files)
        if ($file_name) {
            $options['file_name'] = $file_name;
        }
        
        try {
            // Use file_name to determine extension if provided
            if ($file_name) {
                $extension = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
            } else {
                $extension = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
            }
            
            if ($extension === 'csv') {
                $data = FileParser::parseCSV($file_path, $options);
            } else {
                $data = FileParser::parse($file_path, $options);
            }
            
            $result['success'] = true;
            $result['data'] = $data;
            
        } catch (Exception $e) {
            $result['errors'][] = "File parsing failed: " . $e->getMessage();
        }
        
        return $result;
    }
    
    /**
     * Map fields from parsed data
     * 
     * @param array $rows Parsed rows
     * @param array $mapping Field mapping
     * @param array $headers Column headers
     * @return array Mapped data
     */
    private static function mapFields($rows, $mapping, $headers) {
        return MappingEngine::mapRows($rows, $mapping, $headers);
    }
    
    /**
     * Build import summary
     * 
     * @param array $result Current result
     * @param array $config Import configuration
     * @return array Summary statistics
     */
    private static function buildSummary($result, $config) {
        $total = $result['total_rows'];
        $valid = $result['valid_rows'];
        $invalid = $result['invalid_rows'];
        
        $summary = [
            'total_rows' => $total,
            'valid_rows' => $valid,
            'invalid_rows' => $invalid,
            'success_rate' => $total > 0 ? round(($valid / $total) * 100, 2) : 0,
            'ready_for_import' => $invalid === 0 && $valid > 0,
            'preview_mode' => $config['preview_mode'],
            'validation_mode' => $config['strict_validation'] ? 'strict' : 'permissive'
        ];
        
        return $summary;
    }
    
    /**
     * Get preview data from session
     * 
     * @return array|null Preview data or null if not found
     */
    public static function getPreviewData() {
        if (!isset($_SESSION[self::PREVIEW_SESSION_KEY])) {
            return null;
        }

        $meta = $_SESSION[self::PREVIEW_SESSION_KEY];
        $timestamp = (int) ($meta['timestamp'] ?? 0);
        if ($timestamp <= 0 || time() - $timestamp > self::PREVIEW_SESSION_TIMEOUT) {
            self::clearPreviewData();
            return null;
        }

        // Legacy: full payload stored directly in session
        if (empty($meta['token'])) {
            if (isset($meta['transformed_rows']) || isset($meta['config'])) {
                return $meta;
            }
            self::clearPreviewData();
            return null;
        }

        $path = self::getImportStagingDir() . '/preview_' . $meta['token'] . '.json';
        if (!is_file($path)) {
            if (!empty($meta['file_path']) && is_readable($meta['file_path'])) {
                return $meta;
            }
            self::clearPreviewData();
            return null;
        }

        $payload = json_decode((string) file_get_contents($path), true);
        if (!is_array($payload)) {
            self::clearPreviewData();
            return null;
        }

        return array_merge($meta, $payload);
    }
    
    /**
     * Clear preview data from session
     */
    public static function clearPreviewData() {
        if (isset($_SESSION[self::PREVIEW_SESSION_KEY]['token'])) {
            $token = (string) $_SESSION[self::PREVIEW_SESSION_KEY]['token'];
            if ($token !== '') {
                $path = self::getImportStagingDir() . '/preview_' . $token . '.json';
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }

        unset($_SESSION[self::PREVIEW_SESSION_KEY]);
    }
    
    /**
     * Get default field mapping
     * 
     * @return array Default mapping configuration
     */
    public static function getDefaultMapping() {
        return self::buildDefaultMappingForHeaders();
    }
    
    /**
     * Get supported file types
     * 
     * @return array Supported file extensions
     */
    public static function getSupportedFileTypes() {
        return FileParser::SUPPORTED_TYPES;
    }
    
    /**
     * Check if file type is supported
     * 
     * @param string $file_path Path to file
     * @return bool True if supported
     */
    public static function isFileTypeSupported($file_path) {
        $extension = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
        
        // If no extension, try to detect from file content
        if (empty($extension)) {
            // Check if file exists and is readable
            if (!file_exists($file_path) || !is_readable($file_path)) {
                return false;
            }
            
            // Try to detect by content (simple check for Excel magic bytes)
            $handle = fopen($file_path, 'rb');
            if ($handle) {
                $bytes = fread($handle, 8);
                fclose($handle);
                
                // Excel files start with specific magic bytes
                // XLSX: PK (ZIP archive)
                // XLS: D0 CF 11 E0 (OLE2 compound document)
                if (substr($bytes, 0, 2) === 'PK') {
                    return true; // Likely XLSX
                }
                if (substr($bytes, 0, 4) === "\xD0\xCF\x11\xE0") {
                    return true; // Likely XLS
                }
            }
            
            // Default to false for unknown files without extension
            return false;
        }
        
        return in_array($extension, FileParser::SUPPORTED_TYPES);
    }
    
    /**
     * Execute actual import with DB writes (Step 6)
     * 
     * Processes file and calls submit_risk() for each valid row.
     * Requires user to be logged in (uses $_SESSION['uid'] for submitted_by).
     * 
     * @param array $options Import execution options
     *   - 'status': string - Risk status (default: 'New')
     *   - 'prefix_id': int - Risk prefix ID (default: 0)
     *   - 'project_id': int - Project ID to associate (default: 0)
     *   - 'skip_invalid': bool - Skip invalid rows (default: true)
     *   - 'file_path': string - Path to file to import (optional, uses session if not provided)
     *   - 'file_name': string - Original filename (optional)
     * 
     * @return array Import execution result
     *   - 'success': bool - True if import completed
     *   - 'imported': int - Number of risks imported
     *   - 'failed': int - Number of rows that failed
     *   - 'risk_ids': array - IDs of created risks
     *   - 'errors': array - Error messages
     *   - 'details': array - Per-row results
     */
    public static function executeImport($options = []) {
        $defaults = [
            'status' => 'New',
            'prefix_id' => 0,
            'project_id' => 0,
            'skip_invalid' => true
        ];
        
        $options = array_merge($defaults, $options);

        if (empty($options['import_batch_id'])) {
            $options['import_batch_id'] = 'import_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        }
        
        $result = [
            'success' => false,
            'imported' => 0,
            'updated' => 0,
            'failed' => 0,
            'risk_codes' => [],
            'errors' => [],
            'details' => [],
            'failed_rows' => [],
        ];
        
        if (!isset($_SESSION['uid']) || empty($_SESSION['uid'])) {
            $result['errors'][] = "User not logged in. Import requires authentication.";
            return $result;
        }

        $user_id = (int) $_SESSION['uid'];
        $header_row = 0;
        $source_file_name = (string) ($options['file_name'] ?? '');
        
        // Check RBAC permission to create risks
        if (!self::checkImportPermission($user_id, $result)) {
            return $result;
        }

        // Recover staged file/mapping when preview metadata was lost between requests
        if (empty($options['file_path'])) {
            $preview_data = self::getPreviewData();
            if ($preview_data && !empty($preview_data['file_path']) && is_readable($preview_data['file_path'])) {
                $options['file_path'] = $preview_data['file_path'];
                $options['file_name'] = $options['file_name'] ?? ($preview_data['file_name'] ?? null);
                $options['mapping'] = $options['mapping'] ?? ($preview_data['mapping'] ?? ($preview_data['config']['mapping'] ?? null));
                $options['strict_validation'] = $options['strict_validation'] ?? ($preview_data['config']['strict_validation'] ?? false);
            } else {
                $upload_session = self::getUploadSession();
                if ($upload_session && !empty($upload_session['file_path']) && is_readable($upload_session['file_path']) && !empty($upload_session['mapping'])) {
                    $options['file_path'] = $upload_session['file_path'];
                    $options['file_name'] = $options['file_name'] ?? ($upload_session['file_name'] ?? null);
                    $options['mapping'] = $options['mapping'] ?? $upload_session['mapping'];
                    $options['strict_validation'] = $options['strict_validation'] ?? ($upload_session['strict_validation'] ?? false);
                }
            }
        }
        
        // Get data - either from file or session
        $transformed_rows = [];
        if (!empty($options['file_path'])) {
            $file_path = $options['file_path'];
            $file_name = $options['file_name'] ?? null;

            $upload_session = self::getUploadSession();
            $mapping = $options['mapping'] ?? ($upload_session['mapping'] ?? null);
            $preview_data = self::getPreviewData();
            if (empty($mapping) && $preview_data) {
                $mapping = $preview_data['mapping'] ?? ($preview_data['config']['mapping'] ?? null);
            }

            $config = [
                'mapping' => $mapping ?? [],
                'header_row' => 0,
                'skip_empty_rows' => true,
                'strict_validation' => $options['strict_validation'] ?? false,
                'iso_validation' => false,
                'preview_mode' => false
            ];
            $header_row = (int) ($config['header_row'] ?? 0);
            if ($source_file_name === '' && $file_name) {
                $source_file_name = (string) $file_name;
            }
            
            $process_result = self::processImport($file_path, $config, $file_name);
            
            if (!empty($process_result['errors'])) {
                $result['errors'] = $process_result['errors'];
                return $result;
            }
            
            $transformed_rows = $process_result['transformed_rows'] ?? [];
        } else {
            // Get preview data from session (preferred path after wizard preview)
            $preview_data = self::getPreviewData();
            if (!$preview_data) {
                $result['errors'][] = "No preview data found. Please run preview first.";
                return $result;
            }

            $file_path = $preview_data['file_path'] ?? null;
            if ($file_path && file_exists($file_path)) {
                $config = $preview_data['config'] ?? [];
                $config['preview_mode'] = false;
                $header_row = (int) ($config['header_row'] ?? 0);
                if ($source_file_name === '') {
                    $source_file_name = (string) ($preview_data['file_name'] ?? '');
                }
                $process_result = self::processImport(
                    $file_path,
                    $config,
                    $preview_data['file_name'] ?? null
                );

                if (!empty($process_result['errors'])) {
                    $result['errors'] = $process_result['errors'];
                    return $result;
                }

                $transformed_rows = $process_result['transformed_rows'] ?? [];
            } else {
                $transformed_rows = $preview_data['transformed_rows'] ?? [];
            }
        }
        
        if (empty($transformed_rows)) {
            $result['errors'][] = "No data to import.";
            return $result;
        }
        
        // Process each row
        foreach ($transformed_rows as $index => $row) {
            $row_result = self::initRowImportResult($index, $row, $header_row);
            
            // Skip validation check in import mode - process all transformed rows
            // Validation was already done during processImport
            
            // Check RBAC permission for specific team (if specified)
            $team_id = isset($row['team']) ? (int)$row['team'] : 0;
            if (!self::checkRowPermission($user_id, $team_id, $row_result)) {
                $result['failed']++;
                $result['details'][] = $row_result;
                continue;
            }
            
            try {
                // Re-enrich so stale preview payloads still get DE/CE-derived scores
                $enrich_result = ['errors' => [], 'warnings' => []];
                RiskModelEngine::enrichRow($row, $enrich_result);

    // Scoring-mode aware: CE pipeline rows skip hard LI hybrid failure.
                $helper_path = realpath(__DIR__ . '/../ce_import_helper.php');
                if ($helper_path && is_readable($helper_path)) {
                    require_once $helper_path;
                }
                $scoring_decision = self::decideImportScoringPipeline($row, $options);
                // Hard-fail LI only when L/I will own scoring (invalid CE in CE mode → LI fallback).
                $is_ce_row = ($scoring_decision['pipeline'] === 'CE' && !empty($scoring_decision['ce_valid']));
                $row_result['scoring_mode'] = $scoring_decision['scoring_mode'];
                $row_result['pipeline_used'] = $is_ce_row
                    ? 'CE'
                    : (($scoring_decision['scoring_mode'] === 'CE' && empty($scoring_decision['ce_valid']))
                        ? 'CE_FALLBACK_LI'
                        : $scoring_decision['pipeline']);
                $row_result['ce_detected'] = $scoring_decision['ce_detected'];
                $row_result['ce_valid'] = $scoring_decision['ce_valid'];
                if (!empty($scoring_decision['fallback_reason'])) {
                    $row_result['warnings'][] = 'scoring: ' . $scoring_decision['fallback_reason'];
                }

                if (!function_exists('risk_import_hybrid_validate_row')) {
                    require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
                }
                $hybrid_import = risk_import_hybrid_validate_row($row);
                if (!$hybrid_import['valid'] && !$is_ce_row) {
                    $row_result['errors'] = array_merge(
                        $row_result['errors'],
                        $hybrid_import['errors']
                    );
                    $result['failed']++;
                    $result['details'][] = $row_result;
                    continue;
                }
                if (!$hybrid_import['valid'] && $is_ce_row) {
                    error_log(
                        '[import] CE row: ignoring LI hybrid validation errors: '
                        . implode('; ', $hybrid_import['errors'] ?? [])
                    );
                }
                // Only inject hybrid L/I legs when L/I pipeline will own scoring.
                if (!$is_ce_row && is_array($hybrid_import['legs'])) {
                    $row['current_likelihood'] = $hybrid_import['legs']['current'][0];
                    $row['current_impact'] = $hybrid_import['legs']['current'][1];
                    $row['target_likelihood'] = $hybrid_import['legs']['target'][0];
                    $row['target_impact'] = $hybrid_import['legs']['target'][1];
                }
                if (!$is_ce_row) {
                    $row['treatment_strategy'] = $hybrid_import['strategy'];
                }

                if (!function_exists('risk_find_by_external_id')) {
                    require_once realpath(__DIR__ . '/../risk_import_mode.php');
                }

                // Idempotent UPSERT identity:
                // 1) external_id  2) reference_id  3) subject + assessment + team
                $upsert = self::resolveImportUpsertTarget($row, $options);
                $existing_id = (int) ($upsert['risk_id'] ?? 0);
                foreach (($upsert['warnings'] ?? []) as $warning) {
                    $row_result['warnings'][] = $warning;
                }
                error_log(sprintf(
                    '[import] upsert resolve method=%s risk_id=%d external_id=%s subject=%s',
                    (string) ($upsert['method'] ?? 'none'),
                    $existing_id,
                    (string) ($upsert['external_id'] ?? ''),
                    substr((string) ($row['subject'] ?? ''), 0, 80)
                ));

                if (!empty($upsert['abort'])) {
                    throw new Exception((string) ($upsert['error'] ?? 'Import aborted: missing external_id (strict mode)'));
                }

                if ($existing_id > 0) {
                    self::reimportRisk($existing_id, $row, $user_id, $options);
                    $risk_id = $existing_id;
                    $row_result['reimported'] = true;
                    $row_result['upsert_method'] = (string) ($upsert['method'] ?? 'match');
                } else {
                    $risk_id = self::importRisk($row, $user_id, $options);
                    $row_result['upsert_method'] = 'insert';
                }
                
                if ($risk_id) {
                    $row_result['success'] = true;
                    $row_result['risk_id'] = $risk_id;
                    $row_result['display_id'] = risk_get_display_id((int) $risk_id);

                    self::ensureRiskCode($risk_id, $row);
                    $row_result['risk_code'] = self::getRiskCode($risk_id);

                    if ($row_result['reimported']) {
                        $result['updated']++;
                    } else {
                        $result['imported']++;
                    }
                    if (!empty($row_result['risk_code'])) {
                        $result['risk_codes'][] = $row_result['risk_code'];
                    }

                    $preserve_status = self::getRiskStatus($risk_id) ?? 'new';

                    // Mitigation text first — submit_mitigation replaces existing rows; CE scoring links after.
                    self::applyMitigation($risk_id, $row, $user_id, $preserve_status);

                    // V2 CE path: inputs + engine persist; LI-hybrid path: spreadsheet-owned L/I legs.
                    $score_result = self::applyRiskScoring($risk_id, $row, $user_id, $options);
                    $row_result['scoring_success'] = !empty($score_result['success']);
                    $row_result['pipeline_used'] = (string) ($score_result['pipeline'] ?? $row_result['pipeline_used'] ?? '');
                    if (!empty($score_result['skipped_reason'])) {
                        $row_result['warnings'][] = 'scoring skipped: ' . $score_result['skipped_reason'];
                    }
                    self::finalizeImportedMitigationMetadata($risk_id, $row);
                    // Version sync during mark_imported can overwrite workflow approval_status to DRAFT.
                    self::applyImportedApprovalStatus($risk_id, $row, $options);
                } else {
                    $row_result['errors'][] = "submit_risk returned no risk ID";
                    $result['failed']++;
                }
                
            } catch (Exception $e) {
                $row_result['errors'][] = "Import failed: " . $e->getMessage();
                $result['failed']++;
            }
            
            $result['details'][] = $row_result;
        }
        
        // Determine overall success
        $result['success'] = ($result['imported'] + $result['updated']) > 0;

        $result['failed_rows'] = [];
        foreach ($result['details'] as $detail) {
            if (empty($detail['success'])) {
                $result['failed_rows'][] = $detail;
            }
        }
        if ($result['failed_rows'] !== []) {
            self::storeFailedReport($result['failed_rows'], $source_file_name);
        } else {
            self::clearFailedReport();
        }

        $result['updated_rows'] = array_values(array_filter(
            $result['details'],
            static fn(array $detail) => !empty($detail['reimported'])
        ));
        if ($result['updated_rows'] !== []) {
            self::storeUpdatedReport($result['updated_rows'], $source_file_name);
        } else {
            self::clearUpdatedReport();
        }
        
        // Clear preview data after import
        if ($result['success']) {
            self::clearPreviewData();
            self::clearUploadSession();
        }
        
        return $result;
    }
    
    /**
     * Import a single risk using submit_risk()
     * 
     * @param array $row Transformed row data
     * @param int $user_id User ID importing the risk
     * @param array $options Import options
     * @return int|null Risk ID or null on failure
     */
    private static function importRisk($row, $user_id, $options) {
        // Map transformed fields to submit_risk parameters
        $status = self::resolveImportRiskStatus($row, $options);
        $subject = $row['subject'] ?? '';
        $reference_id = $row['reference_id'] ?? '';
        $regulation = isset($row['regulation']) ? (int)$row['regulation'] : 0;
        $control_number = $row['control_number'] ?? '';
        
        // Handle location (can be ID or name)
        $location = $row['location'] ?? [];
        if (is_numeric($location)) {
            $location = [$location];
        } elseif (is_string($location) && !empty($location)) {
            $location = [$location];
        } else {
            $location = [];
        }
        
        $source = isset($row['source']) ? (int)$row['source'] : 0;
        $category = isset($row['category']) ? (int)$row['category'] : 0;
        $team = isset($row['team']) ? (int)$row['team'] : 0;
        
        // Handle technology (can be array or string)
        $technology = $row['technology'] ?? [];
        if (is_string($technology) && !empty($technology)) {
            $technology = array_map('trim', explode(',', $technology));
        }
        
        $owner = isset($row['owner']) ? (int)$row['owner'] : 0;
        $assessment = $row['assessment'] ?? '';
        $notes = trim((string) ($row['notes'] ?? $row['additional_notes'] ?? ''));
        $project_id = $options['project_id'];
        $submitted_by = $user_id;
        $submission_date = date('Y-m-d H:i:s');
        
        // Handle additional stakeholders
        $additional_stakeholders = $row['additional_stakeholders'] ?? [];
        if (is_string($additional_stakeholders) && !empty($additional_stakeholders)) {
            $additional_stakeholders = array_map('trim', explode(',', $additional_stakeholders));
        }
        if (!is_array($additional_stakeholders)) {
            $additional_stakeholders = [];
        }
        
        // Convert usernames/emails to user IDs
        $additional_stakeholder_ids = [];
        foreach ($additional_stakeholders as $stakeholder) {
            if (is_numeric($stakeholder)) {
                // Already a user ID
                $additional_stakeholder_ids[] = (int)$stakeholder;
            } elseif (function_exists('get_user_value_from_name_or_id')) {
                // Lookup user ID from username/email
                $user_id = get_user_value_from_name_or_id($stakeholder);
                if ($user_id) {
                    $additional_stakeholder_ids[] = (int)$user_id;
                }
            }
        }
        $additional_stakeholders = $additional_stakeholder_ids;
        
        // Handle catalog mappings
        $risk_catalog_mapping = $row['risk_catalog_mapping'] ?? [];
        $threat_catalog_mapping = $row['threat_catalog_mapping'] ?? [];
        if (is_string($risk_catalog_mapping)) {
            $risk_catalog_mapping = array_map('trim', explode(',', $risk_catalog_mapping));
        }
        if (is_string($threat_catalog_mapping)) {
            $threat_catalog_mapping = array_map('trim', explode(',', $threat_catalog_mapping));
        }
        
        $template_group_id = $row['template_group_id'] ?? '';
        $subject_order = true;
        
        // Handle related teams
        $related_teams = $row['related_teams'] ?? [];
        if (is_string($related_teams) && !empty($related_teams)) {
            $related_teams = array_map('trim', explode(',', $related_teams));
        }
        if (!is_array($related_teams)) {
            $related_teams = [];
        }
        $related_teams = array_map('intval', $related_teams);
        
        $prefix_id = $options['prefix_id'];
        
        // Call submit_risk (from includes/functions.php)
        $risk_id = submit_risk(
            $status,
            $subject,
            $reference_id,
            $regulation,
            $control_number,
            $location,
            $source,
            $category,
            $team,
            $technology,
            $owner,
            $assessment,
            $notes,
            $project_id,
            $submitted_by,
            $submission_date,
            $additional_stakeholders,
            $risk_catalog_mapping,
            $threat_catalog_mapping,
            $template_group_id,
            $subject_order,
            $related_teams,
            $prefix_id
        );

        if ($risk_id) {
            self::persistExternalId((int) $risk_id, $row);
        }
        
        return $risk_id ? (int)$risk_id : null;
    }

    /**
     * Resolve stable external id from import row (for re-import sync).
     * Priority: external_id → reference_id.
     */
    private static function resolveExternalId(array $row): string
    {
        foreach (['external_id', 'reference_id'] as $key) {
            if (!isset($row[$key])) {
                continue;
            }
            $value = trim((string) $row[$key]);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * Resolve existing risk for idempotent UPSERT.
     *
     * Priority:
     *  1. external_id / reference_id via risk_find_by_external_id
     *  2. subject + first affected asset (+ team when present)
     *  3. subject (+ team when present)
     *
     * @return array{
     *   risk_id: int,
     *   method: string,
     *   external_id: string,
     *   warnings: array<int, string>,
     *   abort?: bool,
     *   error?: string
     * }
     */
    private static function resolveImportUpsertTarget(array $row, array $options = []): array
    {
        $external_id = self::resolveExternalId($row);
        $warnings = [];
        $strict = !empty($options['strict_external_id'])
            || (isset($options['strict_validation']) && $options['strict_validation'] && getenv('IMPORT_REQUIRE_EXTERNAL_ID') === '1');

        if ($external_id === '') {
            $warnings[] = 'external_id/reference_id missing — re-import may duplicate unless subject/asset match succeeds. Map External ID for deterministic UPSERT.';
            if ($strict) {
                return [
                    'risk_id' => 0,
                    'method' => 'abort',
                    'external_id' => '',
                    'warnings' => $warnings,
                    'abort' => true,
                    'error' => 'strict mode: external_id is required for import',
                ];
            }
        } else {
            $found = risk_find_by_external_id($external_id);
            if ($found > 0) {
                return [
                    'risk_id' => $found,
                    'method' => 'external_id',
                    'external_id' => $external_id,
                    'warnings' => $warnings,
                ];
            }
        }

        $fallback_id = self::findExistingRiskForReimport($row);
        if ($fallback_id > 0) {
            $method = self::describeFallbackMatchMethod($row);
            if ($external_id === '') {
                $warnings[] = "Matched existing risk id={$fallback_id} via {$method}. Prefer mapping external_id.";
            } else {
                // external_id present but not stored yet — still update matched risk and persist key
                $warnings[] = "external_id '{$external_id}' not found in DB; matched id={$fallback_id} via {$method} and will attach external_id.";
            }

            return [
                'risk_id' => $fallback_id,
                'method' => $method,
                'external_id' => $external_id,
                'warnings' => $warnings,
            ];
        }

        return [
            'risk_id' => 0,
            'method' => 'insert',
            'external_id' => $external_id,
            'warnings' => $warnings,
        ];
    }

    private static function describeFallbackMatchMethod(array $row): string
    {
        return 'subject+assessment+team';
    }

    /**
     * Fallback UPSERT identity: subject + assessment + team.
     * Used when Excel row has no resolvable external_id/reference_id match.
     */
    private static function findExistingRiskForReimport(array $row): int
    {
        $subject = trim((string) ($row['subject'] ?? ''));
        if ($subject === '') {
            return 0;
        }

        $assessment = trim((string) ($row['assessment'] ?? ''));
        if ($assessment === '') {
            return 0;
        }

        $team_id = isset($row['team']) ? (int) $row['team'] : 0;
        if ($team_id <= 0) {
            return 0;
        }

        $db = db_open();
        try {
            $sql = "SELECT r.id
                    FROM risks r
                    WHERE r.subject = :subject
                      AND r.assessment = :assessment
                      AND r.team_id = :team
                      AND r.status NOT IN ('Closed', 'Rejected')
                    ORDER BY r.id ASC LIMIT 1";
            $stmt = $db->prepare($sql);
            $stmt->bindValue(':subject', $subject, PDO::PARAM_STR);
            $stmt->bindValue(':assessment', $assessment, PDO::PARAM_STR);
            $stmt->bindValue(':team', $team_id, PDO::PARAM_INT);
            $stmt->execute();
            $id = (int) ($stmt->fetchColumn() ?: 0);
        } catch (Exception $e) {
            error_log('findExistingRiskForReimport failed: ' . $e->getMessage());
            $id = 0;
        }
        db_close($db);

        return $id;
    }

    /**
     * Persist external_id on a newly created risk.
     */
    private static function persistExternalId(int $risk_id, array $row): void
    {
        $external_id = self::resolveExternalId($row);
        if ($external_id === '' || !function_exists('field_exists_in_table')
            || !field_exists_in_table('external_id', 'risks')) {
            return;
        }

        $db = db_open();
        $stmt = $db->prepare('UPDATE risks SET external_id = :eid WHERE id = :id');
        $stmt->bindValue(':eid', $external_id, PDO::PARAM_STR);
        $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    }

    /**
     * Re-import an existing risk by external_id / subject match (update scores, no new row).
     *
     * Allows both LI-based and CE-based risks. Previously CE/control-based threw and
     * blocked synthetic-control updates on re-import.
     */
    private static function reimportRisk(int $risk_id, array $row, int $user_id, array $options): void
    {
        self::persistExternalId($risk_id, $row);

        // Optionally refresh subject/assessment on re-import without recreating the risk.
        $subject = trim((string) ($row['subject'] ?? ''));
        $assessment = (string) ($row['assessment'] ?? '');
        if ($subject === '' && $assessment === '') {
            return;
        }

        $db = db_open();
        try {
            $sets = [];
            $params = [':id' => $risk_id];
            if ($subject !== '') {
                $sets[] = 'subject = :subject';
                $params[':subject'] = $subject;
            }
            if ($assessment !== '') {
                $sets[] = 'assessment = :assessment';
                $params[':assessment'] = $assessment;
            }
            if ($sets !== []) {
                $stmt = $db->prepare('UPDATE risks SET ' . implode(', ', $sets) . ' WHERE id = :id');
                foreach ($params as $key => $value) {
                    $stmt->bindValue($key, $value, $key === ':id' ? PDO::PARAM_INT : PDO::PARAM_STR);
                }
                $stmt->execute();
            }
        } catch (Exception $e) {
            error_log('reimportRisk metadata update failed for risk_id=' . $risk_id . ': ' . $e->getMessage());
        }
        db_close($db);
    }
    
    /**
     * Apply risk scoring to imported risk
     * 
     * @param int $risk_id Risk ID
     * @param array $row Transformed row data with scoring
     * @param int $user_id User ID
     */
    /**
     * Apply risk scoring to imported risk.
     *
     * NO DEFAULT FALLBACK: never invent scores (e.g. 4/5).
     * CE mode: try CE first; if invalid → L/I when valid; if both invalid → skip.
     *
     * @return array{success: bool, pipeline: string, skipped_reason: string|null}
     */
    private static function applyRiskScoring($risk_id, $row, $user_id, array $options = []): array {
        $helper_path = realpath(__DIR__ . '/../ce_import_helper.php');
        if ($helper_path && is_readable($helper_path)) {
            require_once $helper_path;
        }

        $decision = self::decideImportScoringPipeline($row, $options);
        self::logImportScoringDebug((int) $risk_id, $row, $decision, null, null, null);

        if ($decision['pipeline'] === 'NONE') {
            $reason = (string) ($decision['fallback_reason'] ?? 'pipeline_none');
            error_log(sprintf(
                '[import] scoring SKIP risk_id=%d reason=%s — NO DEFAULT FALLBACK',
                (int) $risk_id,
                $reason
            ));
            self::logImportScoringDebug((int) $risk_id, $row, $decision, null, null, $reason);

            return ['success' => false, 'pipeline' => 'NONE', 'skipped_reason' => $reason];
        }

        if ($decision['pipeline'] === 'CE') {
            $ce_result = ['applied' => false, 'reason' => 'ce_not_attempted', 'success' => false];
            if (!empty($decision['ce_valid'])) {
                $ce_result = self::processCeImport((int) $risk_id, $row, (int) $user_id, $options);
            } else {
                $ce_result = [
                    'applied' => false,
                    'reason' => (string) ($decision['fallback_reason'] ?? 'invalid_ce_in_ce_mode'),
                    'success' => false,
                ];
            }

            // Invariant: ce_valid ⇒ applied. If violated, CRITICAL + LI safety fallback.
            if (!empty($decision['ce_valid']) && empty($ce_result['applied'])) {
                error_log(sprintf(
                    '[CE IMPORT BUG] CE valid but not applied risk_id=%d reason=%s oce_l=%s oce_i=%s',
                    (int) $risk_id,
                    (string) ($ce_result['reason'] ?? 'ce_not_applied'),
                    self::debugScalar($row['oce_l'] ?? $row['ce_likelihood'] ?? null),
                    self::debugScalar($row['oce_i'] ?? $row['ce_impact'] ?? null)
                ));

                if (!function_exists('risk_import_hybrid_extract_explicit_legs')) {
                    require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
                }
                $explicit_safety = risk_import_hybrid_extract_explicit_legs($row);
                if (!empty($explicit_safety['has_current'])) {
                    $li = self::syncImportedScoreFields(
                        $risk_id,
                        self::stripCeFieldsForLiPipeline($row),
                        array_merge($options, ['fallback_reason' => 'ce_valid_not_applied_li_safety'])
                    );
                    if (!empty($li['success'])) {
                        $decision_fb = $decision;
                        $decision_fb['pipeline'] = 'CE_FALLBACK_LI';
                        $decision_fb['fallback_reason'] = 'ce_valid_not_applied_li_safety';
                        self::logImportScoringDebug(
                            (int) $risk_id,
                            $row,
                            $decision_fb,
                            $li['current'][0] ?? null,
                            $li['target'][0] ?? null,
                            null
                        );

                        return [
                            'success' => true,
                            'pipeline' => 'CE_FALLBACK_LI',
                            'skipped_reason' => null,
                        ];
                    }
                }

                $skip = 'ce_not_applied:' . (string) ($ce_result['reason'] ?? 'unknown');
                self::logImportScoringDebug((int) $risk_id, $row, $decision, null, null, $skip);

                return ['success' => false, 'pipeline' => 'CE', 'skipped_reason' => $skip];
            }

            if (!empty($ce_result['applied'])) {
                if (self::shouldUseV2CeImportPath((int) $risk_id, $row, $options)) {
                    if (!function_exists('v2_set_risk_calculation_version')) {
                        require_once realpath(__DIR__ . '/../ce_risk_scoring_v2.php');
                    }
                    if (!function_exists('risk_import_hybrid_extract_explicit_legs')) {
                        require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
                    }
                    $explicit = risk_import_hybrid_extract_explicit_legs($row);
                    if (!empty($explicit['has_inherent'])) {
                        self::persistInherentClassicLegs(
                            (int) $risk_id,
                            (int) $explicit['inherent'][0],
                            (int) $explicit['inherent'][1]
                        );
                    }
                    v2_set_risk_calculation_version((int) $risk_id, true, false);
                    $de_current = self::resolveImportDeFraction($row, 'de_current', (int) $risk_id);
                    $de_target = self::resolveImportDeFraction($row, 'de_target', (int) $risk_id);
                    if ($de_current !== null || $de_target !== null) {
                        v2_save_direct_exposure((int) $risk_id, $de_current, $de_target);
                    }
                    if (function_exists('risk_scoring_is_v2') && risk_scoring_is_v2((int) $risk_id)
                        && function_exists('persist_risk_scores_v2')
                    ) {
                        persist_risk_scores_v2(risk_get_display_id((int) $risk_id));
                    }
                }

                $strategy = isset($row['treatment_strategy']) ? (string) $row['treatment_strategy'] : null;
                // CE path must stay CONTROL_BASED/CE_BASED — never mark_imported (LI_BASED).
                self::finalizeImportedCeRiskModeMetadata((int) $risk_id, $row, $options, $strategy);
                self::logImportScoringDebug((int) $risk_id, $row, $decision, 'CE_APPLIED', null, null);

                return ['success' => true, 'pipeline' => 'CE', 'skipped_reason' => null];
            }

            // CE invalid / not applied → L/I fallback (AUTO and CE modes).
            $ce_reason = (string) ($ce_result['reason'] ?? 'ce_not_applied');
            $is_ce_mode = ($decision['scoring_mode'] === 'CE');
            $fallback_reason = $is_ce_mode
                ? 'invalid_ce_in_ce_mode'
                : 'invalid_ce_after_normalization';
            if (!$is_ce_mode && strpos($ce_reason, 'invalid_ce_after_normalization') === 0) {
                $fallback_reason = $ce_reason;
            } elseif (!$is_ce_mode && $ce_reason !== '') {
                $fallback_reason = 'invalid_ce_after_normalization:' . $ce_reason;
            }

            if ($decision['scoring_mode'] === 'AUTO' || $is_ce_mode) {
                error_log(sprintf(
                    '[import] CE invalid risk_id=%d mode=%s reason=%s → fallback LI (fallback_reason=%s)',
                    (int) $risk_id,
                    $decision['scoring_mode'],
                    $ce_reason,
                    $fallback_reason
                ));
                $li = self::syncImportedScoreFields(
                    $risk_id,
                    self::stripCeFieldsForLiPipeline($row),
                    array_merge($options, ['fallback_reason' => $fallback_reason])
                );
                if (empty($li['success'])) {
                    $skip = (string) ($li['skipped_reason'] ?? 'li_fallback_failed');
                    $combined = $fallback_reason . ';' . $skip;
                    self::logImportScoringDebug((int) $risk_id, $row, $decision, null, null, $combined);

                    return [
                        'success' => false,
                        'pipeline' => $is_ce_mode ? 'CE_FALLBACK_LI' : 'LI',
                        'skipped_reason' => $combined,
                    ];
                }

                $pipeline_used = $is_ce_mode ? 'CE_FALLBACK_LI' : 'LI';
                $decision_fb = $decision;
                $decision_fb['pipeline'] = $pipeline_used;
                $decision_fb['fallback_reason'] = $fallback_reason;
                self::logImportScoringDebug(
                    (int) $risk_id,
                    $row,
                    $decision_fb,
                    $li['current'][0] ?? null,
                    $li['target'][0] ?? null,
                    null
                );

                return ['success' => true, 'pipeline' => $pipeline_used, 'skipped_reason' => null];
            }

            // Unreachable for AUTO/CE (both allow LI fallback). Kept for safety.
            return ['success' => false, 'pipeline' => 'CE', 'skipped_reason' => $ce_reason];
        }

        // L/I pipeline — CE fields ignored completely.
        $li = self::syncImportedScoreFields($risk_id, self::stripCeFieldsForLiPipeline($row), $options);
        if (empty($li['success'])) {
            $skip = (string) ($li['skipped_reason'] ?? 'li_invalid');
            self::logImportScoringDebug((int) $risk_id, $row, $decision, null, null, $skip);

            return ['success' => false, 'pipeline' => 'LI', 'skipped_reason' => $skip];
        }

        return ['success' => true, 'pipeline' => 'LI', 'skipped_reason' => null];
    }

    /**
     * Mandatory import scoring debug log (inputs + decision + skip reason).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $decision
     */
    private static function logImportScoringDebug(
        int $risk_id,
        array $row,
        array $decision,
        $final_current,
        $final_target,
        ?string $skipped_reason
    ): void {
        $norm = is_array($decision['ce'] ?? null) ? $decision['ce'] : [];
        error_log(sprintf(
            '[import][score_debug] risk_id=%d scoring_mode=%s ce_detected=%s ce_valid=%s pipeline_used=%s'
            . ' input_current_l=%s input_current_i=%s input_oce_l=%s input_oce_i=%s'
            . ' normalized_ce=%s final_current_score=%s final_target_score=%s skipped_reason=%s fallback_reason=%s',
            $risk_id,
            (string) ($decision['scoring_mode'] ?? ''),
            !empty($decision['ce_detected']) ? '1' : '0',
            !empty($decision['ce_valid']) ? '1' : '0',
            (string) ($decision['pipeline'] ?? ''),
            self::debugScalar($row['current_likelihood'] ?? $row['current_l'] ?? null),
            self::debugScalar($row['current_impact'] ?? $row['current_i'] ?? null),
            self::debugScalar($row['oce_l'] ?? $row['ce_likelihood'] ?? null),
            self::debugScalar($row['oce_i'] ?? $row['ce_impact'] ?? null),
            json_encode([
                'current' => $norm['current'] ?? null,
                'target' => $norm['target'] ?? null,
                'warning' => $norm['warning'] ?? null,
            ], JSON_UNESCAPED_UNICODE),
            self::debugScalar($final_current),
            self::debugScalar($final_target),
            (string) ($skipped_reason ?? ''),
            (string) ($decision['fallback_reason'] ?? '')
        ));
    }

    /** @param mixed $value */
    private static function debugScalar($value): string
    {
        if ($value === null) {
            return 'null';
        }
        if ($value === '') {
            return 'empty';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value);
    }

    /**
     * Resolve IMPORT_SCORING_MODE: CE | LI | AUTO (default AUTO).
     */
    private static function resolveImportScoringMode(array $options = []): string
    {
        $raw = $options['scoring_mode'] ?? $options['import_scoring_mode'] ?? getenv('IMPORT_SCORING_MODE');
        if ($raw === false || $raw === null || $raw === '') {
            $raw = 'AUTO';
        }
        $mode = strtoupper(trim((string) $raw));

        return in_array($mode, ['CE', 'LI', 'AUTO'], true) ? $mode : 'AUTO';
    }

    /**
     * Deterministic CE vs L/I pipeline selection for one import row.
     *
     * @return array{
     *   scoring_mode: string,
     *   ce_detected: bool,
     *   ce_valid: bool,
     *   pipeline: string,
     *   fallback_reason: string|null,
     *   ce: array<string, mixed>|null
     * }
     */
    private static function decideImportScoringPipeline(array $row, array $options = []): array
    {
        $mode = self::resolveImportScoringMode($options);
        $helper_path = realpath(__DIR__ . '/../ce_import_helper.php');
        if ($helper_path && is_readable($helper_path)) {
            require_once $helper_path;
        }

        $ce = function_exists('ce_import_normalize_ce_input')
            ? ce_import_normalize_ce_input($row)
            : [
                'ce_detected' => false,
                'ce_valid' => false,
                'ok' => false,
                'warning' => null,
            ];

        if (function_exists('ce_import_assert_normalized_ce') && !empty($ce['ce_detected'])) {
            $asserted = ce_import_assert_normalized_ce($ce);
            if (empty($asserted['ok'])) {
                $ce['ce_valid'] = false;
                $ce['ok'] = false;
                $ce['is_ce_based'] = false;
                $ce['invalid_reason'] = (string) ($asserted['reason'] ?? 'invalid_ce_after_normalization');
                $ce['warning'] = $ce['invalid_reason'];
                $ce['current'] = null;
                $ce['target'] = null;
            } else {
                $ce['ce_valid'] = true;
                $ce['ok'] = true;
                $ce['is_ce_based'] = true;
                $ce['current'] = $asserted['current'];
                $ce['target'] = $asserted['target'];
            }
        }

        $ce_detected = !empty($ce['ce_detected']);
        $ce_valid = !empty($ce['ce_valid']);

        if ($mode === 'LI') {
            return [
                'scoring_mode' => $mode,
                'ce_detected' => $ce_detected,
                'ce_valid' => $ce_valid,
                'pipeline' => 'LI',
                'fallback_reason' => 'forced_li_mode',
                'ce' => $ce,
            ];
        }

        if ($mode === 'CE') {
            // Always select CE pipeline first; applyRiskScoring falls back to L/I when CE invalid.
            return [
                'scoring_mode' => $mode,
                'ce_detected' => $ce_detected,
                'ce_valid' => $ce_valid,
                'pipeline' => 'CE',
                'fallback_reason' => $ce_valid
                    ? null
                    : 'invalid_ce_in_ce_mode',
                'ce' => $ce,
            ];
        }

        // AUTO
        if ($ce_valid) {
            return [
                'scoring_mode' => $mode,
                'ce_detected' => $ce_detected,
                'ce_valid' => true,
                'pipeline' => 'CE',
                'fallback_reason' => null,
                'ce' => $ce,
            ];
        }

        return [
            'scoring_mode' => $mode,
            'ce_detected' => $ce_detected,
            'ce_valid' => false,
            'pipeline' => 'LI',
            'fallback_reason' => $ce_detected
                ? (string) ($ce['invalid_reason'] ?? 'invalid_ce_after_normalization')
                : 'no_ce_inputs',
            'ce' => $ce,
        ];
    }

    /**
     * Remove CE keys so L/I hybrid path cannot be influenced by CE columns.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function stripCeFieldsForLiPipeline(array $row): array
    {
        $keys = [
            'oce_l', 'oce_i', 'oce_current', 'oce_target',
            'ce_likelihood', 'ce_impact', 'ce_current', 'ce_target',
            'ce_el_fraction', 'ce_ei_fraction', 'ce_l', 'ce_i',
            'ce_current_likelihood', 'ce_current_impact',
            'target_ce_l', 'target_ce_i', 'ce_target_likelihood', 'ce_target_impact',
            'ce_target_l', 'ce_target_i', 'oce_target_l', 'oce_target_i',
            'ce_level', 'ce_level_l', 'ce_level_i',
        ];
        foreach ($keys as $key) {
            unset($row[$key]);
        }

        return $row;
    }

    /**
     * Detect CE-based Excel row (strict: oce_l AND oce_i valid).
     */
    private static function isCeRow(array $row): bool
    {
        $decision = self::decideImportScoringPipeline($row, []);

        return $decision['pipeline'] === 'CE';
    }

    /**
     * CE import path: normalize → assert → synthetic/OCE controls → ALWAYS persist scores.
     * Invariant: ce_valid == true ⇒ applied == true.
     * NOT gated by ce_ui_is_active or V2 flags.
     *
     * @return array{applied: bool, reason: string, success: bool, ce_valid?: bool, ce_persisted?: bool}
     */
    private static function processCeImport(int $risk_id, array $row, int $user_id, array $options = []): array
    {
        error_log('[import] processCeImport start risk_id=' . $risk_id);

        if (!function_exists('ce_import_normalize_ce_input')) {
            $helper_path = realpath(__DIR__ . '/../ce_import_helper.php');
            if ($helper_path && is_readable($helper_path)) {
                require_once $helper_path;
            }
        }

        if (!function_exists('ce_import_normalize_ce_input')) {
            return ['applied' => false, 'reason' => 'ce_helper_missing', 'success' => false, 'ce_valid' => false];
        }

        $norm = ce_import_normalize_ce_input($row);
        $asserted = function_exists('ce_import_assert_normalized_ce')
            ? ce_import_assert_normalized_ce($norm)
            : ['ok' => !empty($norm['ce_valid']), 'reason' => $norm['invalid_reason'] ?? 'normalize_failed'];

        $ce_detected = !empty($norm['ce_detected']);
        $ce_valid = !empty($asserted['ok']);
        $oce_l = $asserted['current']['l'] ?? $norm['oce_l'] ?? $norm['current']['l'] ?? null;
        $oce_i = $asserted['current']['i'] ?? $norm['oce_i'] ?? $norm['current']['i'] ?? null;
        $target_ce_l = $asserted['target']['l'] ?? $norm['target_ce_l'] ?? $norm['target']['l'] ?? null;
        $target_ce_i = $asserted['target']['i'] ?? $norm['target_ce_i'] ?? $norm['target']['i'] ?? null;

        if (!$ce_valid) {
            $reason = (string) ($asserted['reason'] ?? $norm['invalid_reason'] ?? 'invalid_ce');
            error_log(sprintf(
                '[import] processCeImport rejected risk_id=%d ce_detected=%s ce_valid=0 reason=%s oce_l=%s oce_i=%s',
                $risk_id,
                $ce_detected ? '1' : '0',
                $reason,
                self::debugScalar($oce_l),
                self::debugScalar($oce_i)
            ));

            return [
                'applied' => false,
                'reason' => $reason,
                'success' => false,
                'ce_valid' => false,
                'ce_detected' => $ce_detected,
            ];
        }

        // Prefer asserted current pair (post-clamp).
        if (is_array($asserted['current'] ?? null)) {
            $oce_l = (float) $asserted['current']['l'];
            $oce_i = (float) $asserted['current']['i'];
        } else {
            $oce_l = (float) $oce_l;
            $oce_i = (float) $oce_i;
        }

        $control_reason = 'ce_controls';
        $post_result = [];
        $pipeline_used = 'CE_BASED';
        $fallback_reason = null;

        if (function_exists('ce_import_post_process')) {
            $post_result = ce_import_post_process($risk_id, $row, $user_id);
            error_log('[import] processCeImport post_process=' . json_encode([
                'handled' => $post_result['handled'] ?? false,
                'skipped' => $post_result['skipped'] ?? null,
                'created' => $post_result['created'] ?? null,
                'rce_count' => $post_result['rce_count'] ?? null,
                'rce_inserted' => $post_result['rce_inserted'] ?? null,
            ]));

            if (!empty($post_result['handled'])) {
                $control_reason = 'ce_post_process';
            } else {
                $skip = (string) ($post_result['skipped'] ?? '');
                // Always write OCE when CE is valid — never stop before persist.
                self::applyImportedControlEffectiveness($risk_id, $row, $user_id, true);
                $control_reason = $skip !== '' ? ('oce_fallback:' . $skip) : 'oce_fallback';
                if ($skip !== '') {
                    $fallback_reason = $skip;
                }
            }
        } else {
            self::applyImportedControlEffectiveness($risk_id, $row, $user_id);
            $control_reason = 'legacy_effectiveness_writer';
        }

        // Scoring row must exist before CE persist can UPDATE current/target.
        self::ensureRiskScoringRowForCeImport($risk_id, $row);

        // Stay on CE calculation route before persist (avoid LI short-circuit).
        if (!function_exists('risk_set_mode_and_method')) {
            require_once realpath(__DIR__ . '/../risk_import_mode.php');
        }
        if (function_exists('risk_set_mode_and_method')) {
            risk_set_mode_and_method(
                $risk_id,
                RISK_MODE_CONTROL_BASED,
                RISK_CALC_METHOD_CE_BASED,
                $user_id
            );
        }

        // ALWAYS persist when CE is valid (synchronous impl — no deferred queue).
        $persisted = self::persistCeImportScores($risk_id, $oce_l, $oce_i, $target_ce_l, $target_ce_i);

        // --- Post-import invariants (ce_valid ⇒ RCE + CE-based score source) ---
        $rce_count = 0;
        $rce_inserted = false;
        if (function_exists('ce_import_count_current_rce')) {
            $rce_count = ce_import_count_current_rce($risk_id);
            $rce_inserted = $rce_count >= 1;
        } elseif (isset($post_result['rce_count'])) {
            $rce_count = (int) $post_result['rce_count'];
            $rce_inserted = !empty($post_result['rce_inserted']) || $rce_count >= 1;
        }

        $score_source = null;
        $score_fallback_reason = null;
        $current_score = null;
        $inherent_score = null;
        if (function_exists('get_risk_scores')) {
            require_once realpath(__DIR__ . '/../ce_risk_scoring.php');
            $display_id = function_exists('risk_get_display_id')
                ? risk_get_display_id($risk_id)
                : $risk_id;
            $scores = get_risk_scores($display_id);
            if (is_array($scores)) {
                $score_source = (string) ($scores['current']['source'] ?? '');
                $score_fallback_reason = $scores['current']['fallback_reason']
                    ?? $scores['fallback_reason']
                    ?? null;
                $current_score = isset($scores['current']['score'])
                    ? (float) $scores['current']['score']
                    : null;
                $inherent_score = isset($scores['inherent']['score'])
                    ? (float) $scores['inherent']['score']
                    : null;
            }
        }

        $invariant_ok = true;
        $invariant_fail_reason = null;

        if (!$rce_inserted) {
            $invariant_ok = false;
            $invariant_fail_reason = 'missing_current_rce';
        } elseif ($score_source === 'inherent_no_controls') {
            // CE ≈ 0 may legitimately leave residual ≈ inherent; otherwise fail.
            $ce_near_zero = ((float) $oce_l <= 0.01 && (float) $oce_i <= 0.01);
            if (!$ce_near_zero) {
                $invariant_ok = false;
                $invariant_fail_reason = 'score_source_inherent_no_controls';
            }
        } elseif (
            $current_score !== null
            && $inherent_score !== null
            && abs($current_score - $inherent_score) < 1e-6
            && ((float) $oce_l > 0.01 || (float) $oce_i > 0.01)
        ) {
            // Soft warning only when source is layered but scores identical (possible CE edge).
            error_log(sprintf(
                '[import] processCeImport WARN risk_id=%d current_risk==inherent_risk (%.4f) with CE>0'
                . ' oce_l=%s oce_i=%s score_source=%s',
                $risk_id,
                $current_score,
                self::debugScalar($oce_l),
                self::debugScalar($oce_i),
                self::debugScalar($score_source)
            ));
        }

        if ($fallback_reason === null && is_string($score_fallback_reason) && $score_fallback_reason !== '') {
            $fallback_reason = $score_fallback_reason;
        }
        if (!$invariant_ok && $fallback_reason === null) {
            $fallback_reason = $invariant_fail_reason;
        }

        // applied=true only when OCE/RCE invariant holds — never when SYN exists without RCE.
        $applied = $invariant_ok;

        // Mandatory per-row CE import log.
        error_log(sprintf(
            '[import] processCeImport done risk_id=%d ce_valid=1 pipeline_used=%s'
            . ' rce_inserted=%s rce_count=%d score_source=%s fallback_reason=%s'
            . ' applied=%s persisted=%s control_reason=%s oce_l=%s oce_i=%s'
            . ' target_ce_l=%s target_ce_i=%s invariant=%s',
            $risk_id,
            $pipeline_used,
            $rce_inserted ? 'true' : 'false',
            $rce_count,
            self::debugScalar($score_source !== null && $score_source !== '' ? $score_source : 'unknown'),
            self::debugScalar($fallback_reason),
            $applied ? '1' : '0',
            $persisted ? '1' : '0',
            $control_reason,
            self::debugScalar($oce_l),
            self::debugScalar($oce_i),
            self::debugScalar($target_ce_l),
            self::debugScalar($target_ce_i),
            $invariant_ok ? 'ok' : ('FAIL:' . (string) $invariant_fail_reason)
        ));

        if (!$invariant_ok) {
            error_log(sprintf(
                '[import] processCeImport ERROR invariant violated risk_id=%d reason=%s'
                . ' — marking row failed (applied=false)',
                $risk_id,
                (string) $invariant_fail_reason
            ));

            return [
                'applied' => false,
                'reason' => 'invariant_failed:' . (string) $invariant_fail_reason,
                'success' => false,
                'ce_valid' => true,
                'ce_detected' => true,
                'ce_persisted' => $persisted,
                'pipeline_used' => $pipeline_used,
                'rce_inserted' => $rce_inserted,
                'rce_count' => $rce_count,
                'score_source' => $score_source,
                'fallback_reason' => $fallback_reason,
                'oce_l' => $oce_l,
                'oce_i' => $oce_i,
            ];
        }

        return [
            'applied' => true,
            'reason' => $persisted ? ($control_reason . '+persisted') : ($control_reason . '+persist_attempted'),
            'success' => true,
            'ce_valid' => true,
            'ce_detected' => true,
            'ce_persisted' => $persisted,
            'pipeline_used' => $pipeline_used,
            'rce_inserted' => $rce_inserted,
            'rce_count' => $rce_count,
            'score_source' => $score_source,
            'fallback_reason' => $fallback_reason,
            'oce_l' => $oce_l,
            'oce_i' => $oce_i,
        ];
    }

    /**
     * Persist CE-derived current/target scores. Prefer impl to bypass LI route guard
     * (import may have previously marked the risk LI_BASED).
     *
     * @param float|null $oce_l
     * @param float|null $oce_i
     * @param float|null $target_ce_l
     * @param float|null $target_ce_i
     */
    private static function persistCeImportScores(
        int $risk_id,
        $oce_l,
        $oce_i,
        $target_ce_l = null,
        $target_ce_i = null
    ): bool {
        require_once realpath(__DIR__ . '/../ce_risk_scoring.php');
        $display_id = function_exists('risk_get_display_id')
            ? risk_get_display_id($risk_id)
            : $risk_id;

        // OCE already written to risk_control_effectiveness; persist recomputes from stored OCE + DE.
        error_log(sprintf(
            '[import] persistCeImportScores risk_id=%d display_id=%d oce_l=%s oce_i=%s target_ce_l=%s target_ce_i=%s',
            $risk_id,
            (int) $display_id,
            self::debugScalar($oce_l),
            self::debugScalar($oce_i),
            self::debugScalar($target_ce_l),
            self::debugScalar($target_ce_i)
        ));

        if (function_exists('risk_scoring_is_v2') && risk_scoring_is_v2($risk_id)
            && function_exists('persist_risk_scores_v2')
        ) {
            require_once realpath(__DIR__ . '/../ce_risk_scoring_v2.php');

            return (bool) persist_risk_scores_v2($display_id);
        }

        if (function_exists('persist_risk_scores_from_ce_impl')) {
            return (bool) persist_risk_scores_from_ce_impl($display_id);
        }
        if (function_exists('persist_risk_scores_from_ce')) {
            return (bool) persist_risk_scores_from_ce($display_id);
        }

        error_log('[import] persistCeImportScores: persist helper missing risk_id=' . $risk_id);

        return false;
    }

    /**
     * Ensure risk_scoring exists so CE persist can UPDATE current/target scores.
     * Uses explicit inherent L/I or resolvable DE only — never invents default 4/5.
     */
    private static function ensureRiskScoringRowForCeImport(int $risk_id, array $row): bool
    {
        if (self::riskScoringRowExists($risk_id)) {
            return true;
        }

        if (self::ensureRiskScoringRow($risk_id, $row)) {
            return true;
        }

        // DE → classic legs (lossy but explicit from import DE, not a silent 4/5 default).
        $de = RiskModelEngine::resolveDe($row);
        if ($de !== null && $de > 0) {
            [$likelihood, $impact] = RiskModelEngine::decomposeDeToClassicLegs($de);
            if ($likelihood >= 1 && $impact >= 1 && function_exists('submit_risk_scoring')) {
                submit_risk_scoring($risk_id, 1, $likelihood, $impact);
                self::persistInherentRiskScore($risk_id, $de);

                return self::riskScoringRowExists($risk_id);
            }
        }

        error_log(sprintf(
            '[import] ensureRiskScoringRowForCeImport: no scoring row and no inherent/DE for risk_id=%d'
            . ' — CE persist may leave current/target empty until DE/inherent is provided',
            $risk_id
        ));

        return false;
    }

    /**
     * Route optional V2 stamping (DE / calculation version) after processCeImport.
     * Does NOT gate CE pipeline execution. Never true in LI scoring mode.
     */
    private static function shouldUseV2CeImportPath(int $risk_id, array $row, array $options = []): bool {
        if (self::resolveImportScoringMode($options) === 'LI') {
            return false;
        }

        if (!function_exists('risk_scoring_v2_globally_enabled') || !risk_scoring_v2_globally_enabled()) {
            return false;
        }

        if (!self::shouldPersistScoresFromCeEngine($risk_id, $row, $options)) {
            return false;
        }

        if (!function_exists('risk_scoring_is_v2')) {
            require_once realpath(__DIR__ . '/../risk_scoring_router.php');
        }

        if (risk_scoring_is_v2($risk_id)) {
            return true;
        }

        if (!empty($options['import_as_v2'])) {
            return true;
        }

        return function_exists('risk_scoring_v2_default_for_new_risks')
            && risk_scoring_v2_default_for_new_risks();
    }

    /**
     * @return float|null Fraction 0–1
     */
    private static function resolveImportDeFraction(array $row, string $key, int $risk_id = 0): ?float {
        if (!isset($row[$key]) || $row[$key] === '' || !is_numeric($row[$key])) {
            return null;
        }

        $value = (float) $row[$key];

        $fraction = $value > 1.0 ? $value / 100.0 : $value;

        if (!function_exists('v2_normalize_de')) {
            require_once realpath(__DIR__ . '/../ce_risk_scoring_v2.php');
        }

        $display_id = $risk_id > 0 ? risk_get_display_id((int) $risk_id) : 0;

        return v2_normalize_de((float) $fraction, $display_id, 'import:' . $key);
    }

    /**
     * Persist inherent classic L/I only (V2 import inputs).
     */
    private static function persistInherentClassicLegs(int $risk_id, int $likelihood, int $impact): void {
        $likelihood = max(1, min(5, $likelihood));
        $impact = max(1, min(5, $impact));

        $db = db_open();
        try {
            $stmt = $db->prepare(
                'UPDATE risk_scoring
                 SET CLASSIC_likelihood = :likelihood,
                     CLASSIC_impact = :impact,
                     scoring_method = 1
                 WHERE id = :id'
            );
            $stmt->bindValue(':likelihood', $likelihood, PDO::PARAM_INT);
            $stmt->bindValue(':impact', $impact, PDO::PARAM_INT);
            $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
            $stmt->execute();
        } catch (Exception $e) {
            error_log('persistInherentClassicLegs failed for risk_id=' . $risk_id . ': ' . $e->getMessage());
        }
        db_close($db);
    }

    /**
     * Post-import metadata for LI-hybrid path (spreadsheet-owned scores).
     */
    private static function finalizeImportedRiskModeMetadata(
        int $risk_id,
        array $row,
        array $options,
        ?string $strategy = null
    ): void {
        if (!function_exists('risk_import_mode_mark_imported')) {
            require_once realpath(__DIR__ . '/../risk_import_mode.php');
        }
        $batch_id = (string) ($options['import_batch_id'] ?? '');
        $note = (string) ($options['import_note'] ?? '');
        $external_id = self::resolveExternalId($row);
        risk_import_mode_mark_imported($risk_id, $batch_id, $note, $external_id);

        if (!function_exists('risk_import_hybrid_persist_treatment_strategy')) {
            require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
        }
        if ($strategy === null || $strategy === '') {
            if (!function_exists('risk_import_hybrid_resolve_strategy')) {
                require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
            }
            $strategy = risk_import_hybrid_resolve_strategy($row);
        }
        risk_import_hybrid_persist_treatment_strategy($risk_id, (string) $strategy);
    }

    /**
     * Post-import metadata for CE path — keeps CONTROL_BASED / CE_BASED.
     */
    private static function finalizeImportedCeRiskModeMetadata(
        int $risk_id,
        array $row,
        array $options,
        ?string $strategy = null
    ): void {
        if (!function_exists('risk_import_mode_mark_ce_imported')) {
            require_once realpath(__DIR__ . '/../risk_import_mode.php');
        }
        $batch_id = (string) ($options['import_batch_id'] ?? '');
        $note = (string) ($options['import_note'] ?? '');
        $external_id = self::resolveExternalId($row);
        risk_import_mode_mark_ce_imported($risk_id, $batch_id, $note, $external_id);

        if (!function_exists('risk_import_hybrid_persist_treatment_strategy')) {
            require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
        }
        if ($strategy === null || $strategy === '') {
            if (!function_exists('risk_import_hybrid_resolve_strategy')) {
                require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
            }
            $strategy = risk_import_hybrid_resolve_strategy($row);
        }
        risk_import_hybrid_persist_treatment_strategy($risk_id, (string) $strategy);
    }

    /**
     * Ensure imported risks always have a risk_scoring row (required for view/details).
     */
    /**
     * Ensure risk_scoring row exists ONLY when explicit inherent L/I is present.
     * Never invents default likelihood/impact (submit_risk_scoring maps empty→count_of_likelihoods).
     *
     * @return bool True when a scoring row exists (or was safely created)
     */
    private static function ensureRiskScoringRow(int $risk_id, array $row): bool {
        if (self::riskScoringRowExists($risk_id)) {
            return true;
        }

        if (!function_exists('submit_risk_scoring')) {
            return false;
        }

        if (!function_exists('risk_import_hybrid_extract_explicit_legs')) {
            require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
        }
        $explicit = risk_import_hybrid_extract_explicit_legs($row);
        if (empty($explicit['has_inherent'])) {
            error_log(sprintf(
                '[import] ensureRiskScoringRow SKIP create risk_id=%d — no explicit inherent L/I (NO DEFAULT FALLBACK)',
                $risk_id
            ));

            return false;
        }

        $likelihood = (int) $explicit['inherent'][0];
        $impact = (int) $explicit['inherent'][1];
        // Guard: never pass falsy values into submit_risk_scoring (empty/0 → global default 4/5).
        if ($likelihood < 1 || $impact < 1) {
            error_log(sprintf(
                '[import] ensureRiskScoringRow SKIP create risk_id=%d — inherent out of range L=%d I=%d',
                $risk_id,
                $likelihood,
                $impact
            ));

            return false;
        }

        submit_risk_scoring($risk_id, 1, $likelihood, $impact);

        return self::riskScoringRowExists($risk_id);
    }

    /**
     * True when CE score persist is allowed for this import row/mode.
     * Never runs in LI mode. Requires strict valid CE (oce_l AND oce_i).
     */
    private static function shouldPersistScoresFromCeEngine(int $risk_id, array $row, array $options = []): bool {
        if (self::resolveImportScoringMode($options) === 'LI') {
            return false;
        }

        if (!function_exists('persist_risk_scores_from_ce') || !self::riskScoringRowExists($risk_id)) {
            return false;
        }

        if (function_exists('table_exists') && !table_exists('risk_control_effectiveness')) {
            return false;
        }

        $helper_path = realpath(__DIR__ . '/../ce_import_helper.php');
        if ($helper_path && is_readable($helper_path)) {
            require_once $helper_path;
        }
        if (function_exists('ce_import_normalize_ce_input')) {
            $ce = ce_import_normalize_ce_input($row);

            return !empty($ce['ce_valid']);
        }

        if (!function_exists('normalizeCeInput')) {
            require_once realpath(__DIR__ . '/../ce_likelihood_impact.php');
        }

        $ce = normalizeCeInput($row);

        return ($ce['current'] !== null);
    }

    /**
     * Resolve inherent/current/target scores for import persistence.
     *
     * @return array{de: float, current: float, target: float}|null
     */
    private static function resolveImportScoreValues(array $row): ?array {
        $de = RiskModelEngine::resolveDe($row);
        if ($de === null || $de <= 0) {
            return null;
        }

        $legs = RiskModelEngine::resolveImportedLegsBundle($row);
        [$current_l, $current_i] = $legs['current'];
        [$target_l, $target_i] = $legs['target'];

        if (!function_exists('risk_mode_scores_from_legs')) {
            require_once realpath(__DIR__ . '/../risk_import_mode.php');
        }
        $leg_scores = risk_mode_scores_from_legs($current_l, $current_i, $target_l, $target_i);

        return [
            'de' => $de,
            'current' => $leg_scores['current'],
            'target' => $leg_scores['target'],
        ];
    }

    /**
     * Persist inherent risk (DE) on risk_scoring.calculated_risk
     *
     * @param int $risk_id Internal risk ID
     * @param float $de Direct exposure score
     */
    private static function persistInherentRiskScore($risk_id, $de) {
        $db = db_open();
        try {
            $stmt = $db->prepare('UPDATE risk_scoring SET calculated_risk = :de WHERE id = :id');
            $stmt->bindValue(':de', $de);
            $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
            $stmt->execute();
        } catch (Exception $e) {
            error_log('persistInherentRiskScore failed for risk_id=' . $risk_id . ': ' . $e->getMessage());
        }
        db_close($db);
    }

    /**
     * Write import CE values to risk_control_effectiveness and recompute via production engine.
     *
     * Maps ce_current → status=current, ce_target → status=planned (matches UI ce_planned).
     * Uses one implicit/synthetic control when no mitigation controls are linked.
     *
     * @param int $risk_id Internal risk ID
     * @param array $row Transformed import row
     * @param int $user_id User performing import
     */
    private static function applyImportedControlEffectiveness($risk_id, array $row, $user_id, bool $skip_helper = false) {
        // CE pipeline must NOT depend on UI toggle. Always attempt helper first
        // unless caller already ran ce_import_post_process (skip_helper=true).
        $helper_path = realpath(__DIR__ . '/../ce_import_helper.php');
        if ($helper_path && is_readable($helper_path)) {
            require_once $helper_path;
        }

        require_once realpath(__DIR__ . '/../ce_risk_scoring.php');
        require_once realpath(__DIR__ . '/../ce_scale.php');
        require_once realpath(__DIR__ . '/../ce_likelihood_impact.php');

        if (!$skip_helper && function_exists('ce_import_post_process')) {
            $ce_pipeline = ce_import_post_process((int) $risk_id, $row, (int) $user_id);
            error_log('[import] applyImportedControlEffectiveness post_process=' . json_encode([
                'handled' => $ce_pipeline['handled'] ?? false,
                'skipped' => $ce_pipeline['skipped'] ?? null,
                'created' => $ce_pipeline['created'] ?? null,
            ]));
            if (!empty($ce_pipeline['handled'])) {
                return;
            }
            // Only continue for real_controls (upsert OCE onto existing) or create_failed.
            if (($ce_pipeline['skipped'] ?? '') === 'not_ce_based' || ($ce_pipeline['skipped'] ?? '') === 'disabled') {
                // Fall through to implicit/legacy only when CE columns absent or explicitly disabled.
            }
        }

        $ce = normalizeCeInput($row);
        $has_explicit_ce = ($ce['current'] !== null) || ($ce['target'] !== null);

        if (!$has_explicit_ce) {
            if (file_exists(realpath(__DIR__ . '/../ce_implicit_controls.php'))) {
                require_once realpath(__DIR__ . '/../ce_implicit_controls.php');
                $derived = ce_import_resolve_ce_values($risk_id, $row);
                if ($derived['el'] > 0 || $derived['ei'] > 0) {
                    ce_import_ensure_implicit_control($risk_id, $row, $user_id);
                }
            }
            return;
        }

        $control_id = self::ensureImportControlForCe($risk_id, $user_id, $row);
        if ($control_id <= 0) {
            return;
        }

        if (!function_exists('CE_SOURCE_MANUAL_PERCENT')) {
            require_once realpath(__DIR__ . '/../ce_design_operating.php');
        }
        if (!function_exists('ce_change_control_with_context')) {
            require_once realpath(__DIR__ . '/../ce_change_control.php');
        }
        $ce_source = CE_SOURCE_MANUAL_PERCENT;

        ce_change_control_with_context([
            'risk_id' => (int) $risk_id,
            'control_id' => $control_id,
            'source' => CE_CHANGE_SOURCE_IMPORT,
            'user_id' => (int) $user_id,
            'bypass_enforcement' => true,
            'bypass_lifecycle' => true,
        ], static function () use ($risk_id, $control_id, $ce, $ce_source, $row): void {
            // Persist optional control Design Effectiveness (not Direct Exposure).
            // Never write computed CE — only OCE into risk_control_effectiveness.
            if (!function_exists('ce_import_persist_control_design_effectiveness')) {
                require_once realpath(__DIR__ . '/../ce_import_option2.php');
            }
            $de = null;
            $de_l = null;
            $de_i = null;
            if (isset($row['design_effectiveness']) && $row['design_effectiveness'] !== '' && $row['design_effectiveness'] !== null) {
                $de = is_numeric($row['design_effectiveness'])
                    ? (float) $row['design_effectiveness']
                    : null;
            }
            if (isset($row['design_effectiveness_l']) && is_numeric($row['design_effectiveness_l'])) {
                $de_l = (float) $row['design_effectiveness_l'];
            }
            if (isset($row['design_effectiveness_i']) && is_numeric($row['design_effectiveness_i'])) {
                $de_i = (float) $row['design_effectiveness_i'];
            }
            if ($de !== null || $de_l !== null || $de_i !== null) {
                $de_result = ce_import_persist_control_design_effectiveness($control_id, $de, $de_l, $de_i);
                if (!empty($de_result['conflict']) && !empty($de_result['warning'])) {
                    // Conflict is non-fatal: keep existing DE; surface via debug when available.
                    if (function_exists('write_debug_log')) {
                        write_debug_log('[import P3] ' . $de_result['warning']);
                    }
                }
            }

            if ($ce['current'] !== null) {
                $el = (float) $ce['current']['ce_likelihood'];
                $ei = (float) $ce['current']['ce_impact'];
                $level_l = ce_scale_level_from_percent($el);
                $level_i = ce_scale_level_from_percent($ei);
                $seen = [];
                $ok = false;
                ce_change_control_with_context([
                    'context' => 'current',
                    'bypass_lifecycle' => true,
                    'bypass_enforcement' => true,
                ], static function () use ($risk_id, $control_id, $el, $ei, $level_l, $level_i, $ce_source, &$seen, &$ok): void {
                    $ok = ce_upsert_control_effectiveness(
                        (int) $risk_id,
                        $control_id,
                        $el,
                        $ei,
                        'current',
                        $seen,
                        (int) $level_l,
                        (int) $level_i,
                        $ce_source,
                        $ce_source,
                        $ce_source,
                        null,
                        null,
                        null,
                        null,
                        null,
                        null,
                        null,
                        null,
                        true
                    );
                });
                if (!$ok) {
                    error_log(sprintf(
                        '[CE IMPORT CRITICAL] applyImportedControlEffectiveness current RCE failed risk_id=%d control_id=%d oce_l=%.4f oce_i=%.4f',
                        (int) $risk_id,
                        (int) $control_id,
                        $el,
                        $ei
                    ));
                }
            }

            if ($ce['target'] !== null) {
                $el = (float) $ce['target']['ce_likelihood'];
                $ei = (float) $ce['target']['ce_impact'];
                $level_l = ce_scale_level_from_percent($el);
                $level_i = ce_scale_level_from_percent($ei);
                $seen = [];
                $ok = false;
                ce_change_control_with_context([
                    'context' => 'target',
                    'bypass_lifecycle' => true,
                    'bypass_enforcement' => true,
                ], static function () use ($risk_id, $control_id, $el, $ei, $level_l, $level_i, $ce_source, &$seen, &$ok): void {
                    $ok = ce_upsert_control_effectiveness(
                        (int) $risk_id,
                        $control_id,
                        $el,
                        $ei,
                        'planned',
                        $seen,
                        (int) $level_l,
                        (int) $level_i,
                        $ce_source,
                        $ce_source,
                        $ce_source,
                        null,
                        null,
                        null,
                        null,
                        null,
                        null,
                        null,
                        null,
                        true
                    );
                });
                if (!$ok) {
                    error_log(sprintf(
                        '[CE IMPORT CRITICAL] applyImportedControlEffectiveness planned RCE failed risk_id=%d control_id=%d oce_l=%.4f oce_i=%.4f',
                        (int) $risk_id,
                        (int) $control_id,
                        $el,
                        $ei
                    ));
                }
            }
        });

        // Synchronous score persist (no deferred version queue during import).
        if (function_exists('persist_risk_scores_from_ce_impl')) {
            persist_risk_scores_from_ce_impl(risk_get_display_id((int) $risk_id));
        } elseif (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce(risk_get_display_id((int) $risk_id));
        }
    }

    /**
     * Ensure a control definition exists for import OCE (reuse by name, linked control, or create).
     *
     * Match order:
     * 1) Explicit control_definition_id / control_id on the row
     * 2) Match-by-name → existing framework_controls (global definition)
     * 3) First already-linked control on the risk
     * 4) Create new definition (or implicit control when no name)
     *
     * @param int $risk_id Internal risk ID
     * @param int $user_id User ID
     * @param array $row Transformed import row (optional name / DE)
     * @return int Control definition ID or 0
     */
    private static function ensureImportControlForCe($risk_id, $user_id, array $row = []) {
        if (!file_exists(realpath(__DIR__ . '/../ce_implicit_controls.php'))) {
            return 0;
        }

        require_once realpath(__DIR__ . '/../ce_implicit_controls.php');
        if (!function_exists('ce_p3_resolve_definition_by_name')) {
            require_once realpath(__DIR__ . '/../ce_control_normalization.php');
        }

        // Explicit definition id from mapping
        foreach (['control_definition_id', 'control_id'] as $id_key) {
            if (isset($row[$id_key]) && is_numeric($row[$id_key]) && (int) $row[$id_key] > 0) {
                $cid = (int) $row[$id_key];
                if (function_exists('ce_validate_control_id') && ce_validate_control_id($cid)) {
                    return $cid;
                }
            }
        }

        // Match-by-name → reuse global definition (P3 core)
        $control_name = trim((string) (
            $row['control_name']
            ?? $row['control']
            ?? $row['short_name']
            ?? $row['framework_control']
            ?? ''
        ));
        if ($control_name !== '') {
            $de = null;
            if (isset($row['design_effectiveness']) && is_numeric($row['design_effectiveness'])) {
                $de = (float) $row['design_effectiveness'];
            }
            $resolved = ce_p3_resolve_definition_by_name($control_name, [
                'design_effectiveness' => $de,
                'description' => (string) ($row['control_description'] ?? ''),
            ]);
            if ((int) ($resolved['id'] ?? 0) > 0) {
                $control_id = (int) $resolved['id'];
                $mitigation_id = ce_import_ensure_mitigation((int) $risk_id, $user_id);
                if ($mitigation_id > 0) {
                    ce_implicit_link_to_mitigation($mitigation_id, $control_id);
                }

                return $control_id;
            }
        }

        $linked = ce_import_linked_control_ids((int) $risk_id);
        if ($linked !== []) {
            return (int) $linked[0];
        }

        $mitigation_id = ce_import_ensure_mitigation((int) $risk_id, $user_id);
        if ($mitigation_id <= 0) {
            return 0;
        }

        $existing_map = ce_import_get_implicit_map((int) $risk_id);
        if ($existing_map !== null && (int) ($existing_map['control_id'] ?? 0) > 0) {
            $control_id = (int) $existing_map['control_id'];
            ce_implicit_link_to_mitigation($mitigation_id, $control_id);

            return $control_id;
        }

        $control_id = ce_implicit_create_control((int) $risk_id, ['source' => 'import_ce']);
        if ($control_id <= 0) {
            return 0;
        }

        ce_implicit_link_to_mitigation($mitigation_id, $control_id);

        return $control_id;
    }

    
    /**
     * Apply mitigation data to imported risk
     * 
     * @param int $risk_id Risk ID
     * @param array $row Transformed row data with mitigation
     * @param int $user_id User ID
     */
    private static function applyMitigation($risk_id, $row, $user_id, $preserve_status = 'new') {
        $current_solution = $row['current_solution'] ?? '';
        $planning_strategy = $row['planning_strategy'] ?? '';
        $security_requirements = $row['security_requirements'] ?? '';
        $security_recommendations = $row['security_recommendations'] ?? '';
        $current_mitigation_owner = isset($row['current_mitigation_owner'])
            ? (int) $row['current_mitigation_owner']
            : (isset($row['mitigation_owner']) ? (int) $row['mitigation_owner'] : 0);
        $target_mitigation_owner = isset($row['target_mitigation_owner'])
            ? (int) $row['target_mitigation_owner']
            : 0;
        if ($target_mitigation_owner <= 0 && $current_mitigation_owner > 0) {
            $target_mitigation_owner = $current_mitigation_owner;
        }
        $mitigation_team = isset($row['current_mitigation_team'])
            ? $row['current_mitigation_team']
            : (isset($row['mitigation_team']) ? $row['mitigation_team'] : 0);
        $target_mitigation_team = $row['target_mitigation_team'] ?? 0;
        $treatment_strategy = trim((string) ($row['treatment_strategy'] ?? ''));

        $planning_date = '';
        if (!empty($row['planning_date'])) {
            $planning_date = function_exists('format_date')
                ? format_date((string) $row['planning_date'])
                : (string) $row['planning_date'];
        }
        if ($planning_date === '') {
            $planning_date = function_exists('get_default_date_format')
                ? date(get_default_date_format())
                : date('m/d/Y');
        }

        $has_data = !empty($current_solution)
            || !empty($planning_strategy)
            || !empty($security_requirements)
            || !empty($security_recommendations)
            || !empty($row['planning_date'])
            || $treatment_strategy !== ''
            || $current_mitigation_owner > 0
            || $target_mitigation_owner > 0
            || (is_array($mitigation_team) ? count($mitigation_team) > 0 : (int) $mitigation_team > 0)
            || (is_array($target_mitigation_team) ? count($target_mitigation_team) > 0 : (int) $target_mitigation_team > 0);

        if (!$has_data || !function_exists('submit_mitigation')) {
            return;
        }

        $team_ids = is_array($mitigation_team) ? $mitigation_team : ((int) $mitigation_team > 0 ? [(int) $mitigation_team] : []);
        $target_team_ids = is_array($target_mitigation_team)
            ? $target_mitigation_team
            : ((int) $target_mitigation_team > 0 ? [(int) $target_mitigation_team] : []);

        $mitigation_data = [
            'mitigation_for_existing' => 'yes',
            'control_number' => '',
            'current_solution' => $current_solution,
            'security_recommendations' => $security_recommendations,
            'planning_strategy' => $planning_strategy,
            'security_requirements' => $security_requirements,
            'resources' => '',
            'mitigation_effort' => '',
            'mitigation_percent' => '',
            'current_mitigation_owner' => $current_mitigation_owner,
            'target_mitigation_owner' => $target_mitigation_owner > 0 ? $target_mitigation_owner : '',
            'current_mitigation_team' => $team_ids,
            'target_mitigation_team' => $target_team_ids,
            'mitigation_date' => date('m/d/Y H:i:s'),
            'planning_date' => $planning_date,
            'review_date' => null,
            'mitigation_type' => 'Mitigation',
            'current_control_status' => '',
            // Preserve existing links: submit_mitigation DELETEs the mitigation row and
            // save_mitigation_controls() replaces mitigation_to_controls. Empty list would
            // orphan real/SYN links before processCeImport and risk CE double-count.
            'mitigation_controls' => self::resolveExistingMitigationControlIds((int) $risk_id),
        ];

        try {
            submit_mitigation(risk_get_display_id((int) $risk_id), $preserve_status, $mitigation_data, $user_id);
        } catch (Exception $e) {
            error_log("applyMitigation failed for risk_id=$risk_id: " . $e->getMessage());
        }
    }

    /**
     * Capture currently linked control IDs so applyMitigation can reattach them
     * after submit_mitigation recreates the mitigation row.
     *
     * @return array<int, int>
     */
    private static function resolveExistingMitigationControlIds(int $risk_id): array
    {
        if ($risk_id <= 0) {
            return [];
        }

        $helper = realpath(__DIR__ . '/../ce_implicit_controls.php');
        if ($helper && is_readable($helper)) {
            require_once $helper;
        }
        if (!function_exists('ce_import_linked_control_ids')) {
            return [];
        }

        $ids = ce_import_linked_control_ids($risk_id);
        return array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
    }

    /**
     * Normalize import status from spreadsheet row or import options.
     */
    private static function resolveImportRiskStatus(array $row, array $options): string {
        $raw = trim((string) ($row['status'] ?? ''));
        if ($raw === '') {
            $raw = trim((string) ($options['status'] ?? 'New'));
        }

        if (function_exists('risk_raw_looks_like_approval_status') && risk_raw_looks_like_approval_status($raw)) {
            return 'new';
        }

        $key = strtolower($raw);
        $map = [
            'imported' => 'new',
            'new' => 'new',
            'draft' => 'draft',
            'open' => 'open',
            'closed' => 'closed',
            'mitigation' => 'new',
        ];

        return $map[$key] ?? $key;
    }

    /**
     * Set canonical approval_status after import (never write raw spreadsheet values).
     */
    private static function applyImportedApprovalStatus(int $risk_id, array $row, array $options): void {
        if (!function_exists('risk_set_approval_status')) {
            require_once realpath(__DIR__ . '/../risk_approval_status.php');
        }
        if (!risk_approval_status_schema_ready()) {
            return;
        }

        $raw = '';
        if (isset($row['approval_status']) && trim((string) $row['approval_status']) !== ''
            && risk_raw_looks_like_approval_status((string) $row['approval_status'])) {
            $raw = (string) $row['approval_status'];
        } elseif (isset($row['status']) && risk_raw_looks_like_approval_status((string) $row['status'])) {
            $raw = (string) $row['status'];
        } elseif (isset($options['approval_status']) && trim((string) $options['approval_status']) !== '') {
            $raw = (string) $options['approval_status'];
        }

        $normalized = $raw !== ''
            ? risk_normalize_approval_status($raw)
            : risk_import_default_approval_status();

        risk_set_approval_status($risk_id, $normalized);
    }

    private static function riskScoringRowExists(int $risk_id): bool {
        $db = db_open();
        try {
            $stmt = $db->prepare('SELECT id FROM risk_scoring WHERE id = :id LIMIT 1');
            $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
            $stmt->execute();

            return (bool) $stmt->fetchColumn();
        } catch (Exception $e) {
            return false;
        } finally {
            db_close($db);
        }
    }

    /**
     * Ensure every imported risk has a navigable risk_code (team/center prefix or template prefix_code).
     */
    private static function ensureRiskCode(int $risk_id, array $row): void {
        if (self::getRiskCode($risk_id)) {
            return;
        }

        $code = generate_risk_code($risk_id);
        if (!$code) {
            $prefix = trim((string) ($row['prefix_code'] ?? ''));
            if ($prefix === '') {
                $legacy = trim((string) ($row['risk_code_old'] ?? $row['reference_id'] ?? ''));
                if ($legacy !== '' && preg_match('/^([A-Za-z0-9]+)[.\-_]/', $legacy, $m)) {
                    $prefix = $m[1];
                }
            }
            if ($prefix === '' && !empty($row['reference_id'])) {
                $legacy = trim((string) $row['reference_id']);
                if (preg_match('/^([A-Za-z0-9]+)[.\-_]/', $legacy, $m)) {
                    $prefix = $m[1];
                }
            }
            if ($prefix !== '') {
                $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $prefix)) . '-' . $risk_id;
            } else {
                $code = 'RISK-' . $risk_id;
            }
        }

        self::setRiskCode($risk_id, $code);
    }

    private static function setRiskCode(int $risk_id, string $risk_code): void {
        $risk_code = strtoupper(trim($risk_code));
        if ($risk_id <= 0 || $risk_code === '') {
            return;
        }

        $db = db_open();
        try {
            $stmt = $db->prepare('UPDATE risks SET risk_code = :code WHERE id = :id');
            $stmt->bindValue(':code', $risk_code, PDO::PARAM_STR);
            $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
            $stmt->execute();
        } catch (Exception $e) {
            error_log('setRiskCode failed for risk_id=' . $risk_id . ': ' . $e->getMessage());
        }
        db_close($db);
    }

    private static function getRiskStatus(int $risk_id): ?string {
        $db = db_open();
        try {
            $stmt = $db->prepare('SELECT status FROM risks WHERE id = :id LIMIT 1');
            $stmt->bindValue(':id', $risk_id, PDO::PARAM_INT);
            $stmt->execute();
            $status = $stmt->fetchColumn();

            return is_string($status) && $status !== '' ? $status : null;
        } catch (Exception $e) {
            return null;
        } finally {
            db_close($db);
        }
    }

    /**
     * Persist LI-based hybrid scores: explicit current/target L/I, manual overrides, no CE rows.
     */
    /**
     * Persist LI-based hybrid scores from EXPLICIT current/target L/I only.
     * NO DEFAULT FALLBACK: missing/invalid current L/I → skip update.
     *
     * @return array{success: bool, skipped_reason: string|null, current: array{0:int,1:int}|null, target: array{0:int,1:int}|null}
     */
    private static function syncImportedScoreFields(int $risk_id, array $row, array $options = []): array {
        if (!function_exists('risk_import_hybrid_extract_explicit_legs')) {
            require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
        }

        $explicit = risk_import_hybrid_extract_explicit_legs($row);
        if (empty($explicit['has_current'])) {
            $reason = 'missing_or_invalid_current_li';
            error_log(sprintf(
                '[import] syncImportedScoreFields SKIP risk_id=%d reason=%s — NO DEFAULT FALLBACK',
                $risk_id,
                $reason
            ));

            return ['success' => false, 'skipped_reason' => $reason, 'current' => null, 'target' => null];
        }

        $current_l = (int) $explicit['current'][0];
        $current_i = (int) $explicit['current'][1];
        if ($current_l < 1 || $current_l > 5 || $current_i < 1 || $current_i > 5) {
            $reason = 'current_li_out_of_range';
            error_log(sprintf(
                '[import] syncImportedScoreFields SKIP risk_id=%d reason=%s L=%d I=%d',
                $risk_id,
                $reason,
                $current_l,
                $current_i
            ));

            return ['success' => false, 'skipped_reason' => $reason, 'current' => null, 'target' => null];
        }

        // Target: explicit pair, else copy current (documented copy — not a scale default).
        if (!empty($explicit['has_target'])) {
            $target_l = (int) $explicit['target'][0];
            $target_i = (int) $explicit['target'][1];
            if ($target_l < 1 || $target_l > 5 || $target_i < 1 || $target_i > 5) {
                $reason = 'target_li_out_of_range';
                error_log(sprintf(
                    '[import] syncImportedScoreFields SKIP risk_id=%d reason=%s',
                    $risk_id,
                    $reason
                ));

                return ['success' => false, 'skipped_reason' => $reason, 'current' => null, 'target' => null];
            }
        } else {
            $target_l = $current_l;
            $target_i = $current_i;
        }

        $likelihood = !empty($explicit['has_inherent']) ? (int) $explicit['inherent'][0] : $current_l;
        $impact = !empty($explicit['has_inherent']) ? (int) $explicit['inherent'][1] : $current_i;

        // Strategy validation against explicit legs only (no inherited defaults).
        if (!function_exists('risk_import_hybrid_validate_strategy_li')) {
            require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
        }
        $legs = [
            'inherent' => [$likelihood, $impact],
            'current' => [$current_l, $current_i],
            'target' => [$target_l, $target_i],
        ];
        $strategy_result = risk_import_hybrid_validate_strategy_li($row, $legs);
        if (!$strategy_result['valid']) {
            $reason = 'li_strategy_invalid:' . implode(';', $strategy_result['errors'] ?? []);
            error_log(sprintf(
                '[import] syncImportedScoreFields SKIP risk_id=%d reason=%s',
                $risk_id,
                $reason
            ));

            return ['success' => false, 'skipped_reason' => $reason, 'current' => null, 'target' => null];
        }
        $legs = $strategy_result['legs'];
        [$likelihood, $impact] = $legs['inherent'];
        [$current_l, $current_i] = $legs['current'];
        [$target_l, $target_i] = $legs['target'];

        // Create scoring row only with explicit values (never empty → default 4/5).
        if (!self::ensureRiskScoringRow($risk_id, array_merge($row, [
            'likelihood' => $likelihood,
            'impact' => $impact,
            'current_likelihood' => $current_l,
            'current_impact' => $current_i,
        ]))) {
            // Row missing and could not create — insert with explicit classic legs via submit.
            if (function_exists('submit_risk_scoring') && $likelihood >= 1 && $impact >= 1) {
                submit_risk_scoring($risk_id, 1, $likelihood, $impact);
            }
            if (!self::riskScoringRowExists($risk_id)) {
                $reason = 'risk_scoring_row_missing';
                error_log(sprintf(
                    '[import] syncImportedScoreFields SKIP risk_id=%d reason=%s',
                    $risk_id,
                    $reason
                ));

                return ['success' => false, 'skipped_reason' => $reason, 'current' => null, 'target' => null];
            }
        }

        // LI mode invariant: persisted current must equal imported explicit values.
        $mode = self::resolveImportScoringMode($options);
        if ($mode === 'LI') {
            $input_l = risk_import_hybrid_parse_li_level($row['current_likelihood'] ?? $row['current_l'] ?? null);
            $input_i = risk_import_hybrid_parse_li_level($row['current_impact'] ?? $row['current_i'] ?? null);
            if ($input_l !== null && $input_i !== null
                && ((int) $input_l !== (int) $current_l || (int) $input_i !== (int) $current_i)
            ) {
                error_log(sprintf(
                    '[import] CRITICAL LI invariant violated risk_id=%d input=%d/%d persisted_plan=%d/%d',
                    $risk_id,
                    (int) $input_l,
                    (int) $input_i,
                    $current_l,
                    $current_i
                ));
            }
        }

        if (!function_exists('risk_li_audit_fetch_legs')) {
            require_once realpath(__DIR__ . '/../risk_li_audit.php');
        }
        $li_before = risk_li_audit_fetch_legs($risk_id);

        $db = db_open();
        try {
            $sets = [
                'CLASSIC_likelihood = :likelihood',
                'CLASSIC_impact = :impact',
            ];
            $params = [
                ':likelihood' => $likelihood,
                ':impact' => $impact,
                ':id' => $risk_id,
            ];

            if (field_exists_in_table('current_likelihood', 'risk_scoring')) {
                $sets[] = 'current_likelihood = :current_l';
                $sets[] = 'current_impact = :current_i';
                $params[':current_l'] = $current_l;
                $params[':current_i'] = $current_i;
            }
            if (field_exists_in_table('target_likelihood', 'risk_scoring')) {
                $sets[] = 'target_likelihood = :target_l';
                $sets[] = 'target_impact = :target_i';
                $params[':target_l'] = $target_l;
                $params[':target_i'] = $target_i;
            }
            if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
                $sets[] = 'manual_override_current = 1';
            }
            if (field_exists_in_table('manual_override_target', 'risk_scoring')) {
                $sets[] = 'manual_override_target = 1';
            }

            $sql = 'UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id';
            $stmt = $db->prepare($sql);
            foreach ($params as $key => $value) {
                $type = $key === ':id' ? PDO::PARAM_INT : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
                $stmt->bindValue($key, $value, $type);
            }
            $stmt->execute();
        } catch (Exception $e) {
            error_log('syncImportedScoreFields failed for risk_id=' . $risk_id . ': ' . $e->getMessage());
            db_close($db);

            return [
                'success' => false,
                'skipped_reason' => 'persist_failed:' . $e->getMessage(),
                'current' => null,
                'target' => null,
            ];
        }
        db_close($db);

        if (function_exists('risk_li_audit_log_legs_delta')) {
            $li_after = risk_li_audit_fetch_legs($risk_id);
            $import_user = (int) ($options['user_id'] ?? 0);
            $changed_by = $import_user > 0 ? $import_user : (isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null);
            risk_li_audit_log_legs_delta($risk_id, $li_before, $li_after, $changed_by);

            // Post-persist LI invariant check
            if ($mode === 'LI'
                && is_array($li_after)
                && isset($li_after['current_likelihood'], $li_after['current_impact'])
                && ((int) $li_after['current_likelihood'] !== $current_l
                    || (int) $li_after['current_impact'] !== $current_i)
            ) {
                error_log(sprintf(
                    '[import] CRITICAL LI invariant violated after persist risk_id=%d expected=%d/%d got=%s/%s',
                    $risk_id,
                    $current_l,
                    $current_i,
                    (string) $li_after['current_likelihood'],
                    (string) $li_after['current_impact']
                ));
            }
        }

        self::finalizeImportedRiskModeMetadata(
            $risk_id,
            $row,
            $options,
            (string) ($strategy_result['strategy'] ?? 'mitigate')
        );

        if (!function_exists('risk_calculation_refresh_after_li_update')) {
            require_once realpath(__DIR__ . '/../risk_calculation.php');
        }
        risk_calculation_refresh_after_li_update(risk_get_display_id((int) $risk_id));

        error_log(sprintf(
            '[import] syncImportedScoreFields OK risk_id=%d current=%d/%d target=%d/%d fallback_reason=%s',
            $risk_id,
            $current_l,
            $current_i,
            $target_l,
            $target_i,
            (string) ($options['fallback_reason'] ?? '')
        ));

        return [
            'success' => true,
            'skipped_reason' => null,
            'current' => [$current_l, $current_i],
            'target' => [$target_l, $target_i],
        ];
    }

    /**
     * Ensure mitigation ownership, teams, and treatment metadata are persisted after import.
     */
    private static function finalizeImportedMitigationMetadata(int $risk_id, array $row): void {
        if ($risk_id <= 0) {
            return;
        }

        if (!function_exists('risk_import_hybrid_resolve_strategy')) {
            require_once realpath(__DIR__ . '/../risk_import_li_hybrid.php');
        }
        if (!function_exists('risk_target_treatment_normalize')) {
            require_once realpath(__DIR__ . '/../risk_target_treatment.php');
        }
        if (!function_exists('ce_import_ensure_mitigation')) {
            require_once realpath(__DIR__ . '/../ce_implicit_controls.php');
        }

        $strategy = risk_import_hybrid_resolve_strategy($row);
        $current_owner = isset($row['current_mitigation_owner'])
            ? (int) $row['current_mitigation_owner']
            : (isset($row['mitigation_owner']) ? (int) $row['mitigation_owner'] : 0);
        $target_owner = isset($row['target_mitigation_owner']) ? (int) $row['target_mitigation_owner'] : 0;
        if ($target_owner <= 0 && $current_owner > 0) {
            $target_owner = $current_owner;
        }

        $current_team = isset($row['current_mitigation_team'])
            ? $row['current_mitigation_team']
            : ($row['mitigation_team'] ?? 0);
        $target_team = $row['target_mitigation_team'] ?? 0;

        $needs_mitigation = $current_owner > 0
            || $target_owner > 0
            || $strategy !== ''
            || (is_array($current_team) ? count($current_team) > 0 : (int) $current_team > 0)
            || (is_array($target_team) ? count($target_team) > 0 : (int) $target_team > 0)
            || !empty($row['current_solution'])
            || !empty($row['security_recommendations'])
            || !empty($row['planning_date']);

        if (!$needs_mitigation) {
            return;
        }

        $mitigation_id = ce_import_ensure_mitigation($risk_id, 0);
        if ($mitigation_id <= 0) {
            return;
        }

        risk_import_hybrid_persist_treatment_strategy($risk_id, $strategy);

        if (function_exists('risk_target_treatment_sync_legacy_fields')) {
            risk_target_treatment_sync_legacy_fields(
                $risk_id,
                risk_target_treatment_normalize($strategy),
                $target_owner > 0 ? $target_owner : null
            );
        }

        $db = db_open();
        try {
            $sets = [];
            $params = [':risk_id' => $risk_id];

            if ($current_owner > 0 && function_exists('field_exists_in_table') && field_exists_in_table('current_mitigation_owner', 'mitigations')) {
                $sets[] = 'current_mitigation_owner = :current_owner';
                $sets[] = 'mitigation_owner = :current_owner';
                $params[':current_owner'] = $current_owner;
            }
            if ($target_owner > 0 && function_exists('field_exists_in_table') && field_exists_in_table('target_mitigation_owner', 'mitigations')) {
                $sets[] = 'target_mitigation_owner = :target_owner';
                $params[':target_owner'] = $target_owner;
            }
            if ($target_owner > 0 && function_exists('field_exists_in_table') && field_exists_in_table('treatment_owner', 'mitigations')) {
                $sets[] = 'treatment_owner = :target_owner';
            }
            if (!empty($row['planning_date']) && function_exists('field_exists_in_table') && field_exists_in_table('treatment_due_date', 'mitigations')) {
                $sets[] = 'treatment_due_date = :due_date';
                $params[':due_date'] = (string) $row['planning_date'];
            }

            if ($sets !== []) {
                $stmt = $db->prepare('UPDATE mitigations SET ' . implode(', ', $sets) . ' WHERE risk_id = :risk_id');
                foreach ($params as $key => $value) {
                    if ($key === ':risk_id' || $key === ':current_owner' || $key === ':target_owner') {
                        $stmt->bindValue($key, $value, PDO::PARAM_INT);
                    } else {
                        $stmt->bindValue($key, $value, PDO::PARAM_STR);
                    }
                }
                $stmt->execute();
            }
        } catch (Exception $e) {
            error_log('finalizeImportedMitigationMetadata failed for risk_id=' . $risk_id . ': ' . $e->getMessage());
        }
        db_close($db);

        if (function_exists('ownership_save_mitigation_teams')) {
            if (!defined('CE_OWNERSHIP_LIFECYCLE_CURRENT')) {
                require_once realpath(__DIR__ . '/../ce_ownership.php');
            }
            $current_team_ids = is_array($current_team)
                ? array_values(array_filter(array_map('intval', $current_team)))
                : ((int) $current_team > 0 ? [(int) $current_team] : []);
            $target_team_ids = is_array($target_team)
                ? array_values(array_filter(array_map('intval', $target_team)))
                : ((int) $target_team > 0 ? [(int) $target_team] : []);

            if ($current_team_ids !== []) {
                ownership_save_mitigation_teams($mitigation_id, $current_team_ids, CE_OWNERSHIP_LIFECYCLE_CURRENT);
            }
            if ($target_team_ids !== []) {
                ownership_save_mitigation_teams($mitigation_id, $target_team_ids, CE_OWNERSHIP_LIFECYCLE_TARGET);
            }
        }

        if (function_exists('ce_cache_invalidate_by_risk')) {
            require_once realpath(__DIR__ . '/../ce_event_state_cache.php');
            ce_cache_invalidate_by_risk(risk_get_display_id((int) $risk_id));
        }
        unset($GLOBALS['ce_mitigation_by_display_cache'][risk_get_display_id((int) $risk_id)]);
    }

    
    /**
     * Get risk code for a risk ID
     * 
     * @param int $risk_id Risk ID
     * @return string|null Risk code or null
     */
    private static function getRiskCode($risk_id) {
        $db = db_open();
        $stmt = $db->prepare("SELECT risk_code FROM risks WHERE id = :id LIMIT 1");
        $stmt->bindParam(':id', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        db_close($db);
        
        return $result ? $result['risk_code'] : null;
    }
    
    /**
     * Check if user has permission to import risks (RBAC)
     * 
     * @param int $user_id User ID
     * @param array &$result Reference to result array for error messages
     * @return bool True if user has permission
     */
    private static function checkImportPermission($user_id, &$result) {
        // Check if can_create_risk function exists (from permissions.php)
        if (!function_exists('can_create_risk')) {
            // If function doesn't exist, skip RBAC check
            // This allows import to work if permissions system is not loaded
            return true;
        }
        
        // Check general risk creation permission (no specific center/team for initial check)
        $can_create = can_create_risk($user_id);
        
        if (!$can_create) {
            $result['errors'][] = "Permission denied: You do not have authorization to create risks.";
            $result['success'] = false;
            
            // Log permission check failure
            if (function_exists('log_permission_check')) {
                log_permission_check($user_id, 'import_risks', 'execute', false, 'User lacks create_risk permission');
            }
            
            return false;
        }
        
        // Log successful permission check
        if (function_exists('log_permission_check')) {
            log_permission_check($user_id, 'import_risks', 'execute', true, 'User has create_risk permission');
        }
        
        return true;
    }
    
    /**
     * Check if user can create risk for specific team (per-row permission check)
     * 
     * @param int $user_id User ID
     * @param int $team_id Team ID from the row data
     * @param array &$row_result Reference to row result for error messages
     * @return bool True if user has permission for this team
     */
    private static function checkRowPermission($user_id, $team_id, &$row_result) {
        // If no team specified, skip team-level check (will use default)
        if (empty($team_id)) {
            return true;
        }
        
        // Check if can_create_risk function exists
        if (!function_exists('can_create_risk')) {
            return true; // Fall back if permissions not loaded
        }
        
        // Get center_id for the team (if needed)
        $center_id = self::getCenterIdForTeam($team_id);
        
        // Check permission for specific team/center
        $can_create = can_create_risk($user_id, $center_id, $team_id);
        
        if (!$can_create) {
            $row_result['errors'][] = "Permission denied: Cannot create risk for team ID {$team_id}.";
            
            // Log permission check
            if (function_exists('log_permission_check')) {
                log_permission_check($user_id, 'import_risks', 'create_risk_team_' . $team_id, false, 'User lacks permission for this team');
            }
            
            return false;
        }
        
        return true;
    }
    
    /**
     * Get center ID for a team
     * 
     * @param int $team_id Team ID
     * @return int|null Center ID or null
     */
    private static function getCenterIdForTeam($team_id) {
        $db = db_open();
        $stmt = $db->prepare("SELECT center_id FROM team WHERE value = :team_id LIMIT 1");
        $stmt->bindParam(':team_id', $team_id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch();
        db_close($db);
        
        return $result ? (int)$result['center_id'] : null;
    }
    
    /**
     * Check if user has a specific role
     * 
     * @param int $user_id User ID
     * @param string $role_name Role name to check
     * @return bool True if user has the role
     */
    public static function userHasRole($user_id, $role_name) {
        if (!function_exists('has_role')) {
            return false;
        }
        
        return has_role($user_id, $role_name);
    }
    
    /**
     * Get user's RBAC roles
     * 
     * @param int $user_id User ID
     * @return array Array of role names
     */
    public static function getUserRoles($user_id) {
        if (!function_exists('get_user_roles')) {
            return [];
        }
        
        return get_user_roles($user_id);
    }
}
