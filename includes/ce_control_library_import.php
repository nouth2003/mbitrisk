<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once realpath(__DIR__ . '/ce_control_library_db.php');

/**
 * @return array<string, string>
 */
function ce_control_library_import_column_aliases(): array
{
    return [
        'control_id' => 'control_id',
        'controlid' => 'control_id',
        'title' => 'title',
        'description' => 'description',
        'framework' => 'framework',
        'domain' => 'domain',
        // UI "Control Class" (preventive/detective/corrective) → DB control_type
        'control_class' => 'control_type',
        'controlclass' => 'control_type',
        // UI "Control Type" (Technical/Operational/Management) → DB category
        'control_type' => 'category',
        'category' => 'category',
        'cybersecurity_function' => 'csf_function',
        'csf_function' => 'csf_function',
        'operational_capability' => 'operational_capability',
        'security_domain' => 'security_domain',
        'protection_level' => 'protection_level',
        'confidentiality' => 'confidentiality_impact',
        'confidentiality_impact' => 'confidentiality_impact',
        'integrity' => 'integrity_impact',
        'integrity_impact' => 'integrity_impact',
        'availability' => 'availability_impact',
        'availability_impact' => 'availability_impact',
        'threats' => 'threat_ids',
        'threat_ids' => 'threat_ids',
        'tags' => 'tags',
        'use_cases' => 'use_cases',
        'usecases' => 'use_cases',
        'implementation' => 'implementation_guidance',
        'implementation_guidance' => 'implementation_guidance',
        'ai_summary' => 'ai_summary',
        'aisummary' => 'ai_summary',
        'ai_context' => 'ai_context',
        'aicontext' => 'ai_context',
        'ai_keywords' => 'ai_keywords',
        'status' => 'status',
        'title_vi' => 'title_vi',
        'description_vi' => 'description_vi',
        'use_cases_vi' => 'use_cases_vi',
        'implementation_guidance_vi' => 'implementation_guidance_vi',
        'implementation_vi' => 'implementation_guidance_vi',
        'ai_summary_vi' => 'ai_summary_vi',
    ];
}

function ce_control_library_import_normalize_header(string $header): string
{
    $normalized = strtolower(trim($header));
    $normalized = preg_replace('/[^a-z0-9]+/', '_', $normalized) ?? '';
    $normalized = trim((string) $normalized, '_');

    $aliases = ce_control_library_import_column_aliases();

    return $aliases[$normalized] ?? $normalized;
}

/**
 * @param array<int, array<int|string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_control_library_import_rows_from_spreadsheet(array $rows): array
{
    if ($rows === []) {
        return [];
    }

    $header_row = array_shift($rows);
    $field_indexes = [];
    foreach ((array) $header_row as $index => $label) {
        $field = ce_control_library_import_normalize_header((string) $label);
        if ($field !== '') {
            $field_indexes[$index] = $field;
        }
    }

    $mapped = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $record = [];
        foreach ($field_indexes as $index => $field) {
            $record[$field] = isset($row[$index]) ? trim((string) $row[$index]) : '';
        }
        if (implode('', array_map('strval', $record)) === '') {
            continue;
        }
        $mapped[] = $record;
    }

    return $mapped;
}

/**
 * @return array{id:int,name:string}|null
 */
function ce_control_library_import_threat_lookup_maps(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $by_id = [];
    $by_name = [];
    foreach (ce_control_library_threat_catalog_options() as $threat) {
        $id = (int) ($threat['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $by_id[$id] = $threat;
        $name = trim((string) ($threat['name'] ?? ''));
        if ($name !== '') {
            $by_name[strtolower($name)] = $id;
            $by_name[$name] = $id;
        }
    }

    $cache = ['by_id' => $by_id, 'by_name' => $by_name];

    return $cache;
}

/**
 * @return array{ok:bool, threat_ids:array<int,int>, errors:array<int,string>}
 */
function ce_control_library_import_resolve_threats(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return ['ok' => true, 'threat_ids' => [], 'errors' => []];
    }

    $tokens = str_contains($raw, ';')
        ? array_values(array_filter(array_map('trim', explode(';', $raw))))
        : ce_control_library_parse_list_field($raw);
    if ($tokens === []) {
        return ['ok' => true, 'threat_ids' => [], 'errors' => []];
    }

    $maps = ce_control_library_import_threat_lookup_maps();
    $ids = [];
    $errors = [];
    foreach ($tokens as $token) {
        $token = trim((string) $token);
        if ($token === '') {
            continue;
        }

        if (ctype_digit($token)) {
            $id = (int) $token;
            if (isset($maps['by_id'][$id])) {
                $ids[] = $id;
                continue;
            }
            $errors[] = 'unknown_threat_id:' . $token;
            continue;
        }

        if (isset($maps['by_name'][$token])) {
            $ids[] = (int) $maps['by_name'][$token];
            continue;
        }

        $key = strtolower($token);
        if ($key !== '' && isset($maps['by_name'][$key])) {
            $ids[] = (int) $maps['by_name'][$key];
            continue;
        }

        $errors[] = 'unknown_threat:' . $token;
    }

    $ids = array_values(array_unique($ids));
    sort($ids);

    return ['ok' => $errors === [], 'threat_ids' => $ids, 'errors' => $errors];
}

function ce_control_library_import_validate_cia_value(string $value, string $field_label): ?string
{
    $value = strtolower(trim($value));
    if ($value === '') {
        return null;
    }
    if (!in_array($value, ['low', 'medium', 'high'], true)) {
        throw new InvalidArgumentException('Invalid ' . $field_label . ' value: ' . $value);
    }

    return $value;
}

/**
 * @return array{ok:bool, value:?string, error:?string}
 */
function ce_control_library_import_validate_lookup_value(
    string $value,
    string $lookup_table,
    array $defaults,
    string $field_label
): array {
    $value = strtolower(trim($value));
    if ($value === '') {
        return ['ok' => true, 'value' => null, 'error' => null];
    }

    $allowed = ce_control_library_lookup_allowed($lookup_table, $defaults);
    $allowed_lower = array_map(static fn ($v) => strtolower(trim((string) $v)), $allowed);
    if (!in_array($value, $allowed_lower, true)) {
        return [
            'ok' => false,
            'value' => null,
            'error' => 'Invalid ' . $field_label . ' value: ' . $value,
        ];
    }

    foreach ($allowed as $candidate) {
        if (strtolower(trim((string) $candidate)) === $value) {
            return ['ok' => true, 'value' => strtolower(trim((string) $candidate)), 'error' => null];
        }
    }

    return ['ok' => true, 'value' => $value, 'error' => null];
}

function ce_control_library_import_sample_threat_names(int $count = 2): string
{
    $names = [];
    foreach (ce_control_library_threat_catalog_options() as $threat) {
        $name = trim((string) ($threat['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $names[] = $name;
        if (count($names) >= $count) {
            break;
        }
    }

    return implode(', ', $names);
}

function ce_control_library_import_sync_governance_control_class(string $domain): string
{
    $domain = trim($domain);
    if ($domain === '') {
        return '';
    }

    $admin_classes = ce_control_library_admin_control_class_names();
    if (in_array($domain, $admin_classes, true)) {
        return $domain;
    }

    $map = ce_control_library_governance_domain_class_map();

    return (string) ($map[$domain][0] ?? $domain);
}

/**
 * @param array<string, mixed> $row
 * @return array{ok:bool, data:array<string,mixed>, errors:array<int,string>}
 */
function ce_control_library_import_prepare_row(array $row): array
{
    $errors = [];
    $control_id = trim((string) ($row['control_id'] ?? ''));
    $title = trim((string) ($row['title'] ?? ''));
    $description = trim((string) ($row['description'] ?? ''));
    $framework = trim((string) ($row['framework'] ?? 'ISO 27001'));
    $domain = trim((string) ($row['domain'] ?? ''));

    if ($control_id === '') {
        $errors[] = 'control_id_required';
    }
    if ($title === '') {
        $errors[] = 'title_required';
    }
    if ($description === '') {
        $errors[] = 'description_required';
    }
    if ($framework === '' || !ce_control_library_validate_framework($framework)) {
        $errors[] = 'invalid_framework';
    }
    if ($domain === '') {
        $errors[] = 'domain_required';
    } else {
        $domain_map = ce_control_library_governance_domain_class_map();
        if (!isset($domain_map[$domain])) {
            $errors[] = 'invalid_domain';
        }
    }

    $governance_control_class = ce_control_library_import_sync_governance_control_class($domain);

    $control_type_result = ce_control_library_import_validate_lookup_value(
        (string) ($row['control_type'] ?? ''),
        CE_CONTROL_LIBRARY_LOOKUP_CLASS,
        CE_CONTROL_TYPES,
        'Control Class'
    );
    if (!$control_type_result['ok']) {
        $errors[] = (string) $control_type_result['error'];
    }

    $category = trim((string) ($row['category'] ?? ''));
    if ($category !== '') {
        $category_allowed = array_map(
            static fn ($v) => strtolower(trim((string) $v)),
            ce_control_library_category_type_options()
        );
        if (!in_array(strtolower($category), $category_allowed, true)) {
            $errors[] = 'invalid_control_type';
        }
    }

    $csf_result = ce_control_library_import_validate_lookup_value(
        (string) ($row['csf_function'] ?? ''),
        CE_CONTROL_LIBRARY_LOOKUP_CSF,
        CE_CSF_FUNCTIONS,
        'Cybersecurity Function'
    );
    if (!$csf_result['ok']) {
        $errors[] = (string) $csf_result['error'];
    }

    $operational_result = ce_control_library_import_validate_lookup_value(
        (string) ($row['operational_capability'] ?? ''),
        CE_CONTROL_LIBRARY_LOOKUP_OPERATIONAL,
        CE_OPERATIONAL_CAPABILITIES,
        'Operational Capability'
    );
    if (!$operational_result['ok']) {
        $errors[] = (string) $operational_result['error'];
    }

    $security_domain_result = ce_control_library_import_validate_lookup_value(
        (string) ($row['security_domain'] ?? ''),
        CE_CONTROL_LIBRARY_LOOKUP_SECURITY_DOMAIN,
        CE_SECURITY_DOMAINS,
        'Security Domain'
    );
    if (!$security_domain_result['ok']) {
        $errors[] = (string) $security_domain_result['error'];
    }

    $protection_level_result = ce_control_library_import_validate_lookup_value(
        (string) ($row['protection_level'] ?? ''),
        CE_CONTROL_LIBRARY_LOOKUP_PROTECTION,
        CE_PROTECTION_LEVELS,
        'Protection Level'
    );
    if (!$protection_level_result['ok']) {
        $errors[] = (string) $protection_level_result['error'];
    }

    try {
        $confidentiality = ce_control_library_import_validate_cia_value((string) ($row['confidentiality_impact'] ?? ''), 'Confidentiality');
        $integrity = ce_control_library_import_validate_cia_value((string) ($row['integrity_impact'] ?? ''), 'Integrity');
        $availability = ce_control_library_import_validate_cia_value((string) ($row['availability_impact'] ?? ''), 'Availability');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        $confidentiality = null;
        $integrity = null;
        $availability = null;
    }

    $protection_level = $protection_level_result['value'] ?? null;
    if ($confidentiality === null && $protection_level !== null) {
        $confidentiality = $protection_level;
    }
    if ($integrity === null && $protection_level !== null) {
        $integrity = $protection_level;
    }
    if ($availability === null && $protection_level !== null) {
        $availability = $protection_level;
    }

    $threat_result = ce_control_library_import_resolve_threats((string) ($row['threat_ids'] ?? ''));
    if (!$threat_result['ok']) {
        $errors = array_merge($errors, $threat_result['errors']);
    }

    $tags = ce_control_library_parse_list_field($row['tags'] ?? '');
    $status = strtolower(trim((string) ($row['status'] ?? 'active')));
    if ($status !== '' && !in_array($status, ['active', 'inactive'], true)) {
        $errors[] = 'invalid_status';
        $status = 'active';
    }

    $data = [
        'control_id' => $control_id,
        'title' => $title,
        'description' => $description,
        'framework' => $framework,
        'domain' => $domain,
        'control_class' => $governance_control_class,
        'control_type' => $control_type_result['value'],
        'category' => $category,
        'csf_function' => $csf_result['value'],
        'operational_capability' => $operational_result['value'],
        'security_domain' => $security_domain_result['value'],
        'confidentiality_impact' => $confidentiality ?? 'medium',
        'integrity_impact' => $integrity ?? 'medium',
        'availability_impact' => $availability ?? 'medium',
        'threat_ids' => $threat_result['threat_ids'],
        'tags' => $tags,
        'use_cases' => trim((string) ($row['use_cases'] ?? '')),
        'implementation_guidance' => trim((string) ($row['implementation_guidance'] ?? '')),
        'ai_summary' => trim((string) ($row['ai_summary'] ?? '')),
        'ai_context' => trim((string) ($row['ai_context'] ?? '')),
        'ai_keywords' => ce_control_library_parse_list_field($row['ai_keywords'] ?? ''),
        'status' => $status === 'inactive' ? 'inactive' : 'active',
        'is_custom' => true,
    ];

    return ['ok' => $errors === [], 'data' => $data, 'errors' => $errors];
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @param array{dry_run?:bool} $options
 * @return array{
 *   created:int,
 *   updated:int,
 *   failed:int,
 *   errors:array<int, array{row:int,control_id:string,message:string}>,
 *   duplicates:array<int, string>
 * }
 */
function ce_control_library_import_from_rows(array $rows, array $options = []): array
{
    ce_control_library_migrate_schema_if_needed();

    $dry_run = !empty($options['dry_run']);
    $created = 0;
    $updated = 0;
    $failed = 0;
    $errors = [];
    $duplicates = [];
    $seen_control_ids = [];

    foreach ($rows as $index => $row) {
        $row_number = $index + 2;
        $prepared = ce_control_library_import_prepare_row($row);
        $control_id = (string) ($prepared['data']['control_id'] ?? '');

        if ($control_id !== '') {
            if (isset($seen_control_ids[$control_id])) {
                $duplicates[] = $control_id;
            }
            $seen_control_ids[$control_id] = true;
        }

        if (!$prepared['ok']) {
            $failed++;
            $errors[] = [
                'row' => $row_number,
                'control_id' => $control_id,
                'message' => implode('; ', $prepared['errors']),
            ];
            continue;
        }

        $existing = $control_id !== '' ? get_control_library_by_ref($control_id) : null;
        if ($dry_run) {
            if ($existing) {
                $updated++;
            } else {
                $created++;
            }
            continue;
        }

        $result = ce_control_library_upsert_control($prepared['data']);
        if (!$result['ok']) {
            $failed++;
            $errors[] = [
                'row' => $row_number,
                'control_id' => $control_id,
                'message' => implode('; ', $result['errors']),
            ];
            continue;
        }

        if (!$dry_run && $control_id !== '') {
            $vi_translations = [];
            foreach (CE_CONTROL_LIBRARY_TRANSLATABLE_FIELDS as $field) {
                $vi_key = $field . '_vi';
                $vi_value = trim((string) ($row[$vi_key] ?? ''));
                if ($vi_value !== '') {
                    $vi_translations[$field] = $vi_value;
                }
            }
            if ($vi_translations !== []) {
                ce_control_library_save_translations_bulk($control_id, ['vi' => $vi_translations]);
            }
        }

        if ($result['action'] === 'updated') {
            $updated++;
        } else {
            $created++;
        }
    }

    return [
        'created' => $created,
        'updated' => $updated,
        'failed' => $failed,
        'errors' => $errors,
        'duplicates' => array_values(array_unique($duplicates)),
    ];
}

/**
 * @return array<int, array<int|string, mixed>>
 */
function ce_control_library_import_detect_file_extension(string $file_path): string
{
    $extension = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
    if (in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
        return $extension;
    }

    $handle = @fopen($file_path, 'rb');
    if ($handle === false) {
        return '';
    }

    $bytes = fread($handle, 4);
    fclose($handle);
    if (!is_string($bytes) || strlen($bytes) < 4) {
        return '';
    }

    if ($bytes === "PK\x03\x04") {
        return 'xlsx';
    }

    if ($bytes[0] === "\xD0" && $bytes[1] === "\xCF" && $bytes[2] === "\x11" && $bytes[3] === "\xE0") {
        return 'xls';
    }

    return '';
}

/**
 * @return array<int, array<int|string, mixed>>
 */
function ce_control_library_import_load_file(string $file_path, ?string $original_filename = null): array
{
    $extension = '';
    if ($original_filename !== null && trim($original_filename) !== '') {
        $extension = strtolower(pathinfo($original_filename, PATHINFO_EXTENSION));
    }
    if (!in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
        $extension = ce_control_library_import_detect_file_extension($file_path);
    }
    if (!in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
        throw new InvalidArgumentException('invalid_file_format');
    }

    if (!function_exists('getSpreadsheetData')) {
        require_once realpath(__DIR__ . '/functions.php');
    }

    if ($extension === 'csv' || !class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) {
        return getSpreadsheetData($file_path);
    }

    $vendor_autoload = realpath(__DIR__ . '/../vendor/autoload.php');
    if ($vendor_autoload && file_exists($vendor_autoload)) {
        require_once $vendor_autoload;
    }

    if (!class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) {
        return getSpreadsheetData($file_path);
    }

    $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file_path);
    $worksheet = $spreadsheet->getActiveSheet();

    return $worksheet->toArray();
}

/**
 * @return array<int, string>
 */
function ce_control_library_import_template_headers(): array
{
    return [
        'Control ID',
        'Title',
        'Description',
        'Framework',
        'Domain',
        'Control Class',
        'Control Type',
        'Cybersecurity Function',
        'Operational Capability',
        'Security Domain',
        'Protection Level',
        'Confidentiality',
        'Integrity',
        'Availability',
        'Threats',
        'Tags',
        'Use Cases',
        'Implementation',
        'AI Summary',
        'AI Context',
        'AI Keywords',
        'Title (VI)',
        'Description (VI)',
        'Use Cases (VI)',
        'Implementation (VI)',
        'AI Summary (VI)',
    ];
}

/**
 * @return array<int, string>
 */
function ce_control_library_import_template_example_row(): array
{
    $domain_options = ce_control_library_admin_control_class_names();
    $domain = (string) ($domain_options[0] ?? '');
    $category_options = ce_control_library_category_type_options();
    $category = (string) ($category_options[0] ?? 'Technical');

    return [
        'ISO27001-A.5.1',
        'Policies for information security',
        'Information security policy and topic-specific policies shall be defined.',
        'ISO 27001',
        $domain,
        'preventive',
        $category,
        'protect',
        'governance',
        'governance_ecosystem',
        'medium',
        'medium',
        'medium',
        'high',
        ce_control_library_import_sample_threat_names(2),
        'policy,governance',
        'Establish corporate security policy',
        'Document and approve policies annually',
        'Foundational governance control for security program',
        'Use for policy and governance risk scenarios',
        'policy,governance,iso27001',
        '',
        '',
        '',
        '',
        '',
    ];
}

function ce_control_library_import_send_template_xlsx(): void
{
    $vendor_autoload = realpath(__DIR__ . '/../vendor/autoload.php');
    if (!$vendor_autoload || !file_exists($vendor_autoload)) {
        http_response_code(500);
        echo 'PhpSpreadsheet is not available.';
        exit;
    }
    require_once $vendor_autoload;

    if (!class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
        http_response_code(500);
        echo 'PhpSpreadsheet is not available.';
        exit;
    }

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Controls');

    $headers = ce_control_library_import_template_headers();
    foreach ($headers as $col => $header) {
        $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col + 1) . '1';
        $sheet->setCellValue($cell, $header);
        $sheet->getColumnDimension(
            \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col + 1)
        )->setAutoSize(true);
    }

    $example = ce_control_library_import_template_example_row();
    foreach ($example as $col => $value) {
        $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col + 1) . '2';
        $sheet->setCellValue($cell, $value);
    }

    $threat_sheet = $spreadsheet->createSheet();
    $threat_sheet->setTitle('Threat Catalog');
    $threat_sheet->setCellValue('A1', 'Threat Name');
    $threat_sheet->setCellValue('B1', 'Category');
    $threat_row = 2;
    foreach (ce_control_library_threat_catalog_options() as $threat) {
        $name = trim((string) ($threat['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $threat_sheet->setCellValue('A' . $threat_row, $name);
        $threat_sheet->setCellValue('B' . $threat_row, (string) ($threat['category'] ?? ''));
        $threat_row++;
    }
    $threat_sheet->getColumnDimension('A')->setAutoSize(true);
    $threat_sheet->getColumnDimension('B')->setAutoSize(true);

    $notes_sheet = $spreadsheet->createSheet();
    $notes_sheet->setTitle('Notes');
    $notes = [
        'Threats column: enter threat names separated by comma (,) or semicolon (;).',
        'Example: ' . ce_control_library_import_sample_threat_names(2),
        'Control Class (preventive / detective / corrective) maps to execution class.',
        'Control Type (Technical / Operational / Management) maps to implementation category.',
        'Domain is synced to governance control_class automatically.',
        'Cybersecurity Function values: identify, protect, detect, respond, recover',
        'Protection Level can be used alone; empty Confidentiality/Integrity/Availability inherit this value.',
    ];
    foreach ($notes as $index => $note) {
        $notes_sheet->setCellValue('A' . ($index + 1), $note);
    }
    $notes_sheet->getColumnDimension('A')->setWidth(80);

    $spreadsheet->setActiveSheetIndex(0);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="ce_control_library_import_template.xlsx"');
    header('Cache-Control: max-age=0');

    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}
