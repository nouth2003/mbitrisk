<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * import_risks_new.php - Risk Import with Column Mapping and Preview
 */

define('IN_SIMPLERISK', true);

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(0);

// Enable verbose errors when explicitly requested.
$debug = (isset($_REQUEST['debug']) && (string)$_REQUEST['debug'] === '1');
if ($debug) {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ALL);
}

ini_set('log_errors', 1);
// Log to app tmp folder so it's easy to inspect.
$log_file = realpath(__DIR__ . '/../tmp') . '/mbrisk_import_debug.log';
ini_set('error_log', $log_file);

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/display.php'));
require_once(realpath(__DIR__ . '/../includes/alerts.php'));
require_once(realpath(__DIR__ . '/../includes/extras.php'));
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

global $escaper, $lang;
$escaper = new simpleriskEscaper();
$permissions = ['check_governance' => true];
// Allow same-origin embedding (some screens load this flow in an iframe).
// DENY causes Chrome to replace the iframe with chrome-error://chromewebdata and blocks navigation.
add_security_headers(false);
header('X-Frame-Options: SAMEORIGIN');
add_session_check($permissions);
include_csrf_magic();
require_once(language_file());
require_once(realpath(__DIR__ . '/../includes/import/ImportService.php'));
$ce_import_helper = realpath(__DIR__ . '/../includes/ce_import_helper.php');
if ($ce_import_helper && is_readable($ce_import_helper)) {
    require_once $ce_import_helper;
}

$message = '';
$error = '';
$preview_result = null;
$import_result = null;
$mapping_step = null;
$upload_session = ImportService::getUploadSession();
$system_fields = ImportService::getSystemFields();
$preview_columns = ImportService::PREVIEW_DISPLAY_FIELDS;

/**
 * Validate uploaded import file (size, extension, MIME)
 *
 * @return array{ok: bool, error?: string, file_path?: string, file_name?: string, extension?: string}
 */
function validate_import_upload() {
    if (!isset($_FILES['import_file']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Please select a file to upload.'];
    }

    $uploaded_file = $_FILES['import_file']['tmp_name'];
    $file_name = $_FILES['import_file']['name'];
    $file_size = $_FILES['import_file']['size'];
    $extension = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));

    $max_file_size = 10 * 1024 * 1024;
    if ($file_size > $max_file_size) {
        return ['ok' => false, 'error' => 'File too large. Maximum size is 10MB.'];
    }

    if (in_array($extension, ['php', 'php5', 'phtml', 'exe', 'sh', 'bat', 'js'], true)) {
        return ['ok' => false, 'error' => 'Executable files are not allowed for security reasons.'];
    }

    if (!ImportService::isFileTypeSupported($file_name)) {
        return ['ok' => false, 'error' => "Unsupported file type: '{$extension}'. Please upload CSV or XLSX file."];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime_type = $finfo->file($uploaded_file);
    $allowed_mimes = [
        'csv' => ['text/csv', 'text/plain', 'application/csv'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'xls' => ['application/vnd.ms-excel', 'application/msexcel']
    ];

    if (!isset($allowed_mimes[$extension]) || !in_array($mime_type, $allowed_mimes[$extension], true)) {
        return ['ok' => false, 'error' => "File content does not match the declared file type. Detected MIME: {$mime_type}"];
    }

    return [
        'ok' => true,
        'file_path' => $uploaded_file,
        'file_name' => $file_name,
        'extension' => $extension
    ];
}

/**
 * Extract mapping[field] values from POST
 *
 * @return array<string, string>
 */
function get_posted_mapping() {
    if (!isset($_POST['mapping']) || !is_array($_POST['mapping'])) {
        return [];
    }

    $mapping = [];
    foreach ($_POST['mapping'] as $field => $column) {
        $field = preg_replace('/[^a-z0-9_]/', '', (string)$field);
        if ($field === '') {
            continue;
        }
        $mapping[$field] = trim((string)$column);
    }

    return $mapping;
}

if (isset($_POST['action']) && $_POST['action'] === 'download_failed_report') {
    $report = ImportService::getFailedReport();
    if ($report) {
        ImportService::sendFailedReportCsv($report['rows'], $report['file_name'] ?? 'import');
        exit;
    }
    $error = 'No failed-row report is available. Run an import with failures first.';
}

if (isset($_POST['action']) && $_POST['action'] === 'download_updated_report') {
    $report = ImportService::getUpdatedReport();
    if ($report) {
        ImportService::sendUpdatedReportCsv($report['rows'], $report['file_name'] ?? 'import');
        exit;
    }
    $error = 'No updated-row report is available. Run an import that updates existing risks first.';
}

if (isset($_POST['action']) && $_POST['action'] === 'cancel') {
    ImportService::clearUploadSession();
    $upload_session = null;
}

if (isset($_POST['action']) && $_POST['action'] === 'edit_mapping') {
    ImportService::clearPreviewData();
    $upload_session = ImportService::getUploadSession();
}

if (isset($_POST['action']) && $_POST['action'] === 'upload') {
    $upload = validate_import_upload();
    if (!$upload['ok']) {
        $error = $upload['error'];
    } else {
        $store_result = ImportService::storeUploadedFile($upload['file_path'], $upload['file_name']);
        if (!$store_result['success']) {
            $error = implode(' ', $store_result['errors']);
        } else {
            $upload_session = ImportService::getUploadSession();
            $header_result = ImportService::readFileHeaders(
                $upload_session['file_path'],
                $upload_session['file_name']
            );

            if (!$header_result['success']) {
                ImportService::clearUploadSession();
                $upload_session = null;
                $error = implode(' ', $header_result['errors']);
            } else {
                $strict_validation = isset($_POST['strict_validation']);
                $suggested_mapping = ImportService::buildDefaultMappingForHeaders($header_result['headers']);

                ImportService::updateUploadSession([
                    'headers' => $header_result['headers'],
                    'strict_validation' => $strict_validation
                ]);

                $mapping_step = [
                    'file_name' => $upload_session['file_name'],
                    'headers' => $header_result['headers'],
                    'mapping' => $suggested_mapping,
                    'strict_validation' => $strict_validation
                ];
            }
        }
    }
}

if (isset($_POST['action']) && $_POST['action'] === 'preview') {
    $upload_session = ImportService::getUploadSession();
    if (!$upload_session) {
        $error = 'Upload session expired. Please upload your file again.';
    } else {
        $headers = $upload_session['headers'] ?? [];
        if (empty($headers)) {
            $header_result = ImportService::readFileHeaders(
                $upload_session['file_path'],
                $upload_session['file_name']
            );
            if (!$header_result['success']) {
                $error = implode(' ', $header_result['errors']);
            } else {
                $headers = $header_result['headers'];
            }
        }

        if (empty($error)) {
            $posted_mapping = get_posted_mapping();
            if (empty($posted_mapping)) {
                $posted_mapping = $upload_session['mapping'] ?? ImportService::buildDefaultMappingForHeaders($headers);
            }

            $mapping_validation = ImportService::validateUserMapping($posted_mapping, $headers);
            if (!$mapping_validation['valid']) {
                $error = implode(' ', $mapping_validation['errors']);
                $mapping_step = [
                    'file_name' => $upload_session['file_name'],
                    'headers' => $headers,
                    'mapping' => ImportService::resolveMapping($posted_mapping, $headers),
                    'strict_validation' => isset($_POST['strict_validation']) || !empty($upload_session['strict_validation']),
                    'validation_errors' => $mapping_validation['errors']
                ];
            } else {
                $resolved_mapping = ImportService::resolveMapping($posted_mapping, $headers);
                $strict_validation = isset($_POST['strict_validation']) || !empty($upload_session['strict_validation']);

                ImportService::updateUploadSession([
                    'headers' => $headers,
                    'mapping' => $resolved_mapping,
                    'strict_validation' => $strict_validation
                ]);

                $config = [
                    'mapping' => $resolved_mapping,
                    'preview_mode' => true,
                    'preview_limit' => 10,
                    'strict_validation' => $strict_validation,
                    'skip_empty_rows' => true
                ];

                $preview_result = ImportService::processImport(
                    $upload_session['file_path'],
                    $config,
                    $upload_session['file_name']
                );

                if (!empty($mapping_validation['warnings'])) {
                    $preview_result['warnings'] = array_merge(
                        $mapping_validation['warnings'],
                        $preview_result['warnings'] ?? []
                    );
                }
            }
        }
    }
}

if (isset($_POST['action']) && $_POST['action'] === 'import') {
    $upload_session_for_import = ImportService::getUploadSession();
    $options = [
        'status' => $_POST['risk_status'] ?? 'New',
        'prefix_id' => (int)($_POST['prefix_id'] ?? 0),
        'project_id' => (int)($_POST['project_id'] ?? 0),
        'skip_invalid' => true,
        'file_name' => $upload_session_for_import['file_name'] ?? null,
    ];

    $import_result = ImportService::executeImport($options);

    if ($import_result['success']) {
        $imported = (int) ($import_result['imported'] ?? 0);
        $updated = (int) ($import_result['updated'] ?? 0);
        $failed = (int) ($import_result['failed'] ?? 0);
        $message = "Successfully imported {$imported} risk(s).";
        if ($updated > 0) {
            $message .= " Updated {$updated} existing risk(s).";
        }
        if ($failed > 0) {
            $message .= " {$failed} row(s) failed — see the failure report below.";
        }
        if (!empty($import_result['risk_codes'])) {
            $count = count($import_result['risk_codes']);
            if ($count > 10) {
                $display_codes = array_slice($import_result['risk_codes'], 0, 10);
                $message .= ' Risk Codes: ' . implode(', ', $display_codes) . " ... ({$count} total)";
            } else {
                $message .= ' Risk Codes: ' . implode(', ', $import_result['risk_codes']);
            }
        }
    } else {
        $err_text = implode(' ', $import_result['errors'] ?? []);
        if ($err_text === '' || stripos($err_text, 'No preview data') !== false) {
            $error = 'Preview session expired. Please upload and preview your file again.';
        } else {
            $error = 'Import failed. ' . $err_text;
        }
    }
}

if (!$mapping_step && $upload_session && !empty($upload_session['headers']) && !$preview_result && !$import_result) {
    $mapping_step = [
        'file_name' => $upload_session['file_name'],
        'headers' => $upload_session['headers'],
        'mapping' => $upload_session['mapping'] ?? ImportService::buildDefaultMappingForHeaders($upload_session['headers']),
        'strict_validation' => !empty($upload_session['strict_validation'])
    ];
}

require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(['blockUI', 'CUSTOM:common.js'], $permissions);

$field_groups = [
    'core' => 'Core Risk Fields',
    'assignment' => 'Assignment',
    'quantitative' => 'DE / CE Quantitative Model',
    'scoring' => 'CIA Impact',
    'catalog' => 'Catalog & Classification',
    'mitigation' => 'Mitigation',
];
?>

<script>
// Prevent embedding this flow in iframes.
// When the parent frame is an error origin (e.g. chrome-error://chromewebdata due to SSL issues),
// Chrome will block navigation to https://localhost/... and the import will fail.
try {
    if (window.top && window.top !== window.self) {
        window.top.location = window.location.href;
    }
} catch (e) {
    // If we cannot access window.top due to cross-origin restrictions,
    // fall back to leaving the page as-is.
}
</script>

<style>
.import-container { max-width: 1200px; margin: 20px auto; padding: 20px; }
.section { background: #fff; border: 1px solid #ddd; border-radius: 4px; padding: 20px; margin-bottom: 20px; }
.section h3 { margin-top: 0; border-bottom: 2px solid #0073aa; padding-bottom: 10px; }
.form-row { margin-bottom: 15px; }
.form-row label { display: block; font-weight: bold; margin-bottom: 5px; }
.form-row input[type="file"], .form-row select { width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 3px; }
.btn { padding: 10px 20px; border: none; border-radius: 3px; cursor: pointer; font-size: 14px; margin-right: 10px; display: inline-block; }
.btn-primary { background: #0073aa; color: white; }
.btn-success { background: #46b450; color: white; }
.btn-secondary { background: #666; color: white; }
.btn:hover { opacity: 0.9; }
.alert { padding: 12px; border-radius: 3px; margin-bottom: 20px; }
.alert-success { background: #d4edda; border: 1px solid #c3e6cb; color: #155724; }
.alert-error { background: #f8d7da; border: 1px solid #f5c6cb; color: #721c24; }
.summary-box { display: flex; gap: 20px; margin-bottom: 20px; flex-wrap: wrap; }
.summary-item { flex: 1; min-width: 140px; background: #f9f9f9; padding: 15px; border-radius: 3px; text-align: center; }
.summary-item .number { font-size: 32px; font-weight: bold; color: #0073aa; }
.summary-item .label { color: #666; font-size: 12px; text-transform: uppercase; }
.preview-table { width: 100%; border-collapse: collapse; margin-top: 15px; font-size: 13px; }
.preview-table th, .preview-table td { padding: 10px; border: 1px solid #ddd; text-align: left; vertical-align: top; }
.preview-table th { background: #f5f5f5; font-weight: bold; }
.preview-table tr.valid { background: #d4edda; }
.preview-table tr.invalid { background: #f8d7da; }
.failed-report-box { border: 1px solid #f5c6cb; background: #fff5f5; border-radius: 4px; padding: 16px; margin-top: 20px; }
.failed-report-box h4 { margin-top: 0; color: #721c24; }
.updated-report-box { border: 1px solid #b8daff; background: #f0f7ff; border-radius: 4px; padding: 16px; margin-top: 20px; }
.updated-report-box h4 { margin-top: 0; color: #004085; }
.validation-errors { color: #721c24; font-size: 12px; }
.mapping-config { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-top: 10px; }
.mapping-group { margin-bottom: 24px; }
.mapping-group h4 { margin: 0 0 10px; color: #0073aa; font-size: 14px; text-transform: uppercase; letter-spacing: 0.5px; }
.mapping-item { display: flex; flex-direction: column; }
.mapping-item label { font-size: 12px; color: #666; margin-bottom: 4px; }
.mapping-item label .required-mark { color: #dc3232; }
.mapping-item select { padding: 6px; border: 1px solid #ddd; border-radius: 2px; font-size: 13px; }
.mapping-item select.required-missing { border-color: #dc3232; background: #fff5f5; }
.info-box { background: #e7f3ff; border-left: 4px solid #0073aa; padding: 12px; margin-bottom: 20px; }
.step-indicator { display: flex; gap: 8px; margin-bottom: 20px; flex-wrap: wrap; }
.step-indicator span { padding: 6px 12px; border-radius: 3px; background: #f0f0f0; color: #666; font-size: 13px; }
.step-indicator span.active { background: #0073aa; color: #fff; }
.step-indicator span.done { background: #d4edda; color: #155724; }
.file-badge { display: inline-block; background: #f0f0f0; padding: 4px 10px; border-radius: 3px; font-size: 13px; margin-bottom: 10px; }
@media (max-width: 900px) {
    .mapping-config { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 600px) {
    .mapping-config { grid-template-columns: 1fr; }
}
</style>

<div class="import-container">
    <h2>Risk Import with Preview</h2>

    <div class="step-indicator">
        <span class="<?php echo (!$mapping_step && !$preview_result && !$import_result) ? 'active' : 'done'; ?>">1. Upload</span>
        <span class="<?php echo ($mapping_step && !$preview_result) ? 'active' : (($preview_result || $import_result) ? 'done' : ''); ?>">2. Map Columns</span>
        <span class="<?php echo ($preview_result && !$import_result) ? 'active' : ($import_result ? 'done' : ''); ?>">3. Preview</span>
        <span class="<?php echo $import_result ? 'active' : ''; ?>">4. Import</span>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <?php if (!$mapping_step && !$preview_result && !$import_result): ?>
    <div class="section">
        <h3>Step 1: Upload File</h3>
        <div class="info-box">
            <strong>Supported formats:</strong> CSV, XLSX, XLS<br>
            <strong>How it works:</strong> Upload any spreadsheet, map columns to SimpleRisk fields, preview validation, then import.<br>
            <strong>Hybrid LI import (default):</strong> Map inherent <strong>Likelihood / Impact</strong>, <strong>Current L/I</strong>, <strong>Target L/I</strong>, and optional <strong>Treatment Strategy</strong> (mitigate, avoid, transfer, accept). Import stores scores as L/I-based without control effectiveness rows. Convert to CE-based later from the risk view.<br>
            <strong>CE columns:</strong> Ignored during LI-based import (warning shown in preview). Use conversion to derive CE from stored L/I.<br>
            <strong>Documentation:</strong> <code>docs/risk-management/HYBRID_LI_IMPORT.md</code><br>
            <strong>Legacy templates:</strong> Likelihood × Impact columns are still auto-detected and converted to DE.<br>
            <strong>Required mapping:</strong> Subject must be mapped to a column.<br>
            <strong>Default mapping:</strong> Column names matching the standard template are auto-detected on the next step.
        </div>

        <form method="post" enctype="multipart/form-data" target="_top">
            <div class="form-row">
                <label for="import_file">Select File:</label>
                <input type="file" name="import_file" id="import_file" accept=".csv,.xlsx,.xls" required>
            </div>

            <div class="form-row">
                <label>
                    <input type="checkbox" name="strict_validation" value="1">
                    Strict validation (fail on any warning)
                </label>
            </div>

            <div class="form-row" style="margin-top: 20px;">
                <button type="submit" name="action" value="upload" class="btn btn-primary">Upload &amp; Map Columns</button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($mapping_step): ?>
    <div class="section">
        <h3>Step 2: Map Columns</h3>
        <div class="file-badge">File: <?php echo htmlspecialchars($mapping_step['file_name']); ?></div>

        <div class="info-box">
            Match each SimpleRisk field to a column from your file. Only <strong>Subject</strong> is required.
            Map <strong>Control Name</strong> to reuse a global control definition (P3); otherwise an implicit control may be created.
            Map <strong>OCE Likelihood</strong> + <strong>OCE Impact</strong> (legacy Excel "CE Likelihood/Impact" still maps here) for Operational Effectiveness (per risk).
            Optionally map <strong>Design Effectiveness (DE)</strong> on the definition — conflicts keep the existing DE (no silent overwrite). Final CE is computed at runtime from DE + OCE.
            Scalar <strong>OCE Current</strong> / <strong>OCE Target</strong> work when Excel has a single OCE column.
            Unmapped fields are ignored during import.
        </div>

        <?php if (!empty($mapping_step['validation_errors'])): ?>
            <div class="alert alert-error">
                <?php foreach ($mapping_step['validation_errors'] as $validation_error): ?>
                    <div><?php echo htmlspecialchars($validation_error); ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form method="post" target="_top">
            <?php if ($mapping_step['strict_validation']): ?>
                <input type="hidden" name="strict_validation" value="1">
            <?php endif; ?>

            <?php
            $fields_by_group = [];
            foreach ($system_fields as $field_name => $meta) {
                $group = $meta['group'] ?? 'core';
                $fields_by_group[$group][$field_name] = $meta;
            }

            foreach ($field_groups as $group_key => $group_label):
                if (empty($fields_by_group[$group_key])) {
                    continue;
                }
            ?>
            <div class="mapping-group">
                <h4><?php echo htmlspecialchars($group_label); ?></h4>
                <div class="mapping-config">
                    <?php foreach ($fields_by_group[$group_key] as $field_name => $meta):
                        $selected = $mapping_step['mapping'][$field_name] ?? '';
                        $is_required = !empty($meta['required']);
                        $missing_required = $is_required && ($selected === '' || !in_array($selected, $mapping_step['headers'], true));
                    ?>
                    <div class="mapping-item">
                        <label for="mapping_<?php echo htmlspecialchars($field_name); ?>">
                            <?php echo htmlspecialchars($meta['label']); ?>
                            <?php if ($is_required): ?><span class="required-mark">*</span><?php endif; ?>
                        </label>
                        <select
                            name="mapping[<?php echo htmlspecialchars($field_name); ?>]"
                            id="mapping_<?php echo htmlspecialchars($field_name); ?>"
                            <?php echo $missing_required ? 'class="required-missing"' : ''; ?>
                            <?php echo $is_required ? 'required' : ''; ?>
                        >
                            <option value="">-- Not mapped --</option>
                            <?php foreach ($mapping_step['headers'] as $header): ?>
                                <option value="<?php echo htmlspecialchars($header); ?>" <?php echo ($selected === $header) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($header); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>

            <div class="form-row" style="margin-top: 20px;">
                <button type="submit" name="action" value="preview" class="btn btn-primary">Preview Import</button>
                <button type="submit" name="action" value="cancel" class="btn btn-secondary">Start Over</button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <?php if ($preview_result): ?>
    <div class="section">
        <h3>Step 3: Preview Results</h3>

        <?php if (!empty($upload_session['file_name'])): ?>
            <div class="file-badge">File: <?php echo htmlspecialchars($upload_session['file_name']); ?></div>
        <?php endif; ?>

        <?php if (!empty($preview_result['mapping'])): ?>
            <div class="info-box" style="font-size: 13px;">
                <strong>Active mapping:</strong>
                <?php
                $mapped_summary = [];
                foreach ($preview_result['mapping'] as $field => $column) {
                    $label = $system_fields[$field]['label'] ?? $field;
                    $mapped_summary[] = htmlspecialchars($label) . ' → ' . htmlspecialchars($column);
                }
                echo implode(' | ', array_slice($mapped_summary, 0, 8));
                if (count($mapped_summary) > 8) {
                    echo ' | ... (' . count($mapped_summary) . ' fields mapped)';
                }
                ?>
            </div>
        <?php endif; ?>

        <div class="summary-box">
            <div class="summary-item">
                <div class="number"><?php echo (int)$preview_result['total_rows']; ?></div>
                <div class="label">Total Rows</div>
            </div>
            <div class="summary-item">
                <div class="number" style="color: #46b450;"><?php echo (int)$preview_result['valid_rows']; ?></div>
                <div class="label">Valid Rows</div>
            </div>
            <div class="summary-item">
                <div class="number" style="color: #dc3232;"><?php echo (int)$preview_result['invalid_rows']; ?></div>
                <div class="label">Invalid Rows</div>
            </div>
            <div class="summary-item">
                <div class="number"><?php echo (float)($preview_result['summary']['success_rate'] ?? 0); ?>%</div>
                <div class="label">Success Rate</div>
            </div>
        </div>

        <?php if (!empty($preview_result['warnings'])): ?>
            <div class="alert" style="background: #fff3cd; border-color: #ffeaa7; color: #856404;">
                <strong>Warnings:</strong>
                <ul>
                    <?php foreach ($preview_result['warnings'] as $warning): ?>
                        <li><?php echo htmlspecialchars($warning); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!empty($preview_result['errors'])): ?>
            <div class="alert alert-error">
                <strong>Errors:</strong>
                <ul>
                    <?php foreach (array_slice($preview_result['errors'], 0, 10) as $preview_error): ?>
                        <li><?php echo htmlspecialchars($preview_error); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!empty($preview_result['preview_data'])): ?>
            <h4>Preview (First <?php echo count($preview_result['preview_data']); ?> Rows)</h4>
            <table class="preview-table">
                <thead>
                    <tr>
                        <th>Row</th>
                        <th><?php echo $escaper->escapeHtml($lang['ExcelRow'] ?? 'Excel Row'); ?></th>
                        <th>Status</th>
                        <?php foreach ($preview_columns as $column_field):
                            $column_label = $system_fields[$column_field]['label']
                                ?? ucwords(str_replace('_', ' ', $column_field));
                        ?>
                            <th><?php echo htmlspecialchars($column_label); ?></th>
                        <?php endforeach; ?>
                        <th>Errors/Warnings</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($preview_result['preview_data'] as $row): ?>
                    <tr class="<?php echo $row['valid'] ? 'valid' : 'invalid'; ?>">
                        <td><?php echo (int)$row['row_number']; ?></td>
                        <td><?php echo (int)($row['excel_row_number'] ?? $row['row_number']); ?></td>
                        <td>
                            <?php if ($row['valid']): ?>
                                <span style="color: #46b450;">Valid</span>
                            <?php else: ?>
                                <span style="color: #dc3232;">Invalid</span>
                            <?php endif; ?>
                        </td>
                        <?php foreach ($preview_columns as $column_field):
                            $value = $row['transformed_data'][$column_field] ?? '';
                            if (is_array($value)) {
                                $value = implode(', ', $value);
                            }
                            $display = RiskModelEngine::formatPreviewValue(
                                $column_field,
                                $value,
                                $row['transformed_data'] ?? []
                            );
                            if (mb_strlen($display) > 40) {
                                $display = mb_substr($display, 0, 40) . '...';
                            }
                        ?>
                            <td><?php echo htmlspecialchars($display); ?></td>
                        <?php endforeach; ?>
                        <td class="validation-errors">
                            <?php
                            $issues = array_merge($row['errors'], $row['warnings']);
                            echo htmlspecialchars(implode('; ', array_slice($issues, 0, 3)));
                            if (count($issues) > 3) {
                                echo ' ...';
                            }
                            ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <?php if ($preview_result['summary']['ready_for_import'] ?? false): ?>
            <div class="info-box" style="margin-top: 20px;">
                <strong>Ready for import!</strong> All rows passed validation. No need to re-upload the file.
            </div>

            <form method="post" style="margin-top: 20px;" target="_top">
                <h4>Import Options</h4>

                <div class="form-row">
                    <label for="risk_status">Risk Status:</label>
                    <select name="risk_status" id="risk_status">
                        <option value="New" selected>New</option>
                        <option value="Draft">Draft</option>
                        <option value="Imported">Imported</option>
                    </select>
                </div>

                <button type="submit" name="action" value="import" class="btn btn-success">
                    Execute Import (<?php echo (int)$preview_result['valid_rows']; ?> Risks)
                </button>
                <button type="submit" name="action" value="edit_mapping" class="btn btn-primary">Edit Column Mapping</button>
                <button type="submit" name="action" value="cancel" class="btn btn-secondary">Start Over</button>
            </form>
        <?php else: ?>
            <div class="alert alert-error" style="margin-top: 20px;">
                <strong>Cannot import:</strong> Some rows failed validation. Adjust your mapping or fix the data and preview again.
            </div>
            <form method="post" style="display: inline;" target="_top">
                <?php if ($upload_session && !empty($upload_session['mapping'])): ?>
                    <?php foreach ($upload_session['mapping'] as $field => $column): ?>
                        <input type="hidden" name="mapping[<?php echo htmlspecialchars($field); ?>]" value="<?php echo htmlspecialchars($column); ?>">
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if (!empty($upload_session['strict_validation'])): ?>
                    <input type="hidden" name="strict_validation" value="1">
                <?php endif; ?>
                <button type="submit" name="action" value="preview" class="btn btn-primary">Re-run Preview</button>
                <button type="submit" name="action" value="edit_mapping" class="btn btn-primary">Edit Column Mapping</button>
                <button type="submit" name="action" value="cancel" class="btn btn-secondary">Start Over</button>
            </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($import_result): ?>
    <div class="section">
        <h3>Step 4: Import Results</h3>

        <div class="summary-box">
            <div class="summary-item">
                <div class="number" style="color: #46b450;"><?php echo (int)$import_result['imported']; ?></div>
                <div class="label">Imported</div>
            </div>
            <?php if (!empty($import_result['updated'])): ?>
            <div class="summary-item">
                <div class="number" style="color: #0073aa;"><?php echo (int)$import_result['updated']; ?></div>
                <div class="label">Updated</div>
            </div>
            <?php endif; ?>
            <div class="summary-item">
                <div class="number" style="color: #dc3232;"><?php echo (int)$import_result['failed']; ?></div>
                <div class="label">Failed</div>
            </div>
        </div>

        <?php
        $failed_rows = $import_result['failed_rows'] ?? array_values(array_filter(
            $import_result['details'] ?? [],
            static function ($detail) {
                return empty($detail['success']);
            }
        ));
        ?>
        <?php if (!empty($failed_rows)): ?>
        <div class="failed-report-box">
            <h4><?php echo $escaper->escapeHtml($lang['ImportFailedRowsReport'] ?? 'Failed Import Report'); ?></h4>
            <p style="margin-top: 0;">
                <?php echo $escaper->escapeHtml($lang['ImportFailedRowsReportHelp'] ?? 'The following Excel rows were not imported. Fix the issues and re-import those rows.'); ?>
            </p>
            <form method="post" style="margin-bottom: 12px;" target="_top">
                <button type="submit" name="action" value="download_failed_report" class="btn btn-secondary">
                    <?php echo $escaper->escapeHtml($lang['DownloadFailedRowsCsv'] ?? 'Download CSV Report'); ?>
                </button>
            </form>
            <table class="preview-table">
                <thead>
                    <tr>
                        <th><?php echo $escaper->escapeHtml($lang['ExcelRow'] ?? 'Excel Row'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['DataRow'] ?? 'Data Row'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['PrefixCode'] ?? 'Prefix Code'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['Subject'] ?? 'Subject'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['Errors'] ?? 'Errors'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($failed_rows as $failed_row): ?>
                    <tr class="invalid">
                        <td><?php echo (int)($failed_row['excel_row_number'] ?? 0); ?></td>
                        <td><?php echo (int)($failed_row['row_number'] ?? 0); ?></td>
                        <td><?php echo htmlspecialchars($failed_row['prefix_code'] ?? '-'); ?></td>
                        <td><?php echo htmlspecialchars($failed_row['subject'] ?? '-'); ?></td>
                        <td class="validation-errors">
                            <?php echo !empty($failed_row['errors']) ? htmlspecialchars(implode('; ', $failed_row['errors'])) : '-'; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php
        $updated_rows = $import_result['updated_rows'] ?? array_values(array_filter(
            $import_result['details'] ?? [],
            static function ($detail) {
                return !empty($detail['reimported']);
            }
        ));
        ?>
        <?php if (!empty($updated_rows)): ?>
        <div class="updated-report-box">
            <h4><?php echo $escaper->escapeHtml($lang['ImportUpdatedRowsReport'] ?? 'Updated Risks Report'); ?></h4>
            <p style="margin-top: 0;">
                <?php echo $escaper->escapeHtml($lang['ImportUpdatedRowsReportHelp'] ?? 'The following Excel rows matched existing risks and were updated in place.'); ?>
            </p>
            <form method="post" style="margin-bottom: 12px;" target="_top">
                <button type="submit" name="action" value="download_updated_report" class="btn btn-secondary">
                    <?php echo $escaper->escapeHtml($lang['DownloadUpdatedRowsCsv'] ?? 'Download CSV Report'); ?>
                </button>
            </form>
            <table class="preview-table">
                <thead>
                    <tr>
                        <th><?php echo $escaper->escapeHtml($lang['ExcelRow'] ?? 'Excel Row'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['DataRow'] ?? 'Data Row'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['PrefixCode'] ?? 'Prefix Code'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['Subject'] ?? 'Subject'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['RiskCode'] ?? 'Risk Code'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['DisplayId'] ?? 'Display ID'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['MatchedVia'] ?? 'Matched Via'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($updated_rows as $updated_row): ?>
                    <tr>
                        <td><?php echo (int)($updated_row['excel_row_number'] ?? 0); ?></td>
                        <td><?php echo (int)($updated_row['row_number'] ?? 0); ?></td>
                        <td><?php echo htmlspecialchars($updated_row['prefix_code'] ?? '-'); ?></td>
                        <td><?php echo htmlspecialchars($updated_row['subject'] ?? '-'); ?></td>
                        <td><?php echo htmlspecialchars($updated_row['risk_code'] ?? '-'); ?></td>
                        <td><?php echo !empty($updated_row['display_id']) ? (int) $updated_row['display_id'] : ((int) ($updated_row['risk_id'] ?? 0) > 0 ? risk_get_display_id((int) $updated_row['risk_id']) : '-'); ?></td>
                        <td><?php echo htmlspecialchars($updated_row['upsert_method'] ?? '-'); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if (!empty($import_result['risk_ids'])): ?>
            <p><strong>Created Risk IDs (display):</strong>
                <?php
                $display_links = [];
                foreach ($import_result['details'] as $detail) {
                    if (empty($detail['success'])) {
                        continue;
                    }
                    $display_id = (int) ($detail['display_id'] ?? risk_get_display_id((int) ($detail['risk_id'] ?? 0)));
                    $code = $detail['risk_code'] ?? '';
                    if ($code !== '' && function_exists('get_risk_url')) {
                        $display_links[] = '<a href="' . htmlspecialchars(get_risk_url($code, true)) . '">' . htmlspecialchars($code) . '</a>';
                    } elseif ($display_id > 0) {
                        $href = function_exists('get_risk_url') ? get_risk_url($display_id) : ('/management/view.php?id=' . $display_id);
                        $display_links[] = '<a href="' . htmlspecialchars($href) . '">' . (int) $display_id . '</a>';
                    }
                }
                echo implode(', ', $display_links);
                ?>
            </p>
        <?php endif; ?>

        <?php if (!empty($import_result['details'])): ?>
            <h4><?php echo $escaper->escapeHtml($lang['ImportAllRowsSummary'] ?? 'All Rows Summary'); ?></h4>
            <table class="preview-table">
                <thead>
                    <tr>
                        <th><?php echo $escaper->escapeHtml($lang['ExcelRow'] ?? 'Excel Row'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['DataRow'] ?? 'Data Row'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['Status'] ?? 'Status'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['DisplayId'] ?? 'Display ID'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['RiskCode'] ?? 'Risk Code'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['Subject'] ?? 'Subject'); ?></th>
                        <th><?php echo $escaper->escapeHtml($lang['Errors'] ?? 'Errors'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $details_count = count($import_result['details']);
                    $display_limit = 50;
                    $display_details = array_slice($import_result['details'], 0, $display_limit);
                    foreach ($display_details as $detail):
                    ?>
                    <tr class="<?php echo $detail['success'] ? 'valid' : 'invalid'; ?>">
                        <td><?php echo (int)($detail['excel_row_number'] ?? $detail['row_number']); ?></td>
                        <td><?php echo (int)$detail['row_number']; ?></td>
                        <td><?php echo $detail['success'] ? 'Success' : 'Failed'; ?></td>
                        <td><?php echo !empty($detail['display_id']) ? (int) $detail['display_id'] : ($detail['risk_id'] ? risk_get_display_id((int) $detail['risk_id']) : '-'); ?></td>
                        <td><?php echo $detail['risk_code'] ? htmlspecialchars($detail['risk_code']) : '-'; ?></td>
                        <td><?php echo htmlspecialchars($detail['subject'] ?? '-'); ?></td>
                        <td class="validation-errors">
                            <?php echo !empty($detail['errors']) ? htmlspecialchars(implode('; ', $detail['errors'])) : '-'; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if ($details_count > $display_limit): ?>
                    <tr>
                        <td colspan="7" style="text-align: center; font-style: italic;">
                            ... <?php echo $details_count - $display_limit; ?> more rows hidden (<?php echo $details_count; ?> total)
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <form method="post" style="margin-top: 20px;" target="_top">
            <button type="submit" name="action" value="cancel" class="btn btn-primary">Import More Risks</button>
        </form>
    </div>
    <?php endif; ?>
</div>

<?php
render_footer();
?>
