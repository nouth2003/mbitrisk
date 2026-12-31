<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use Throwable;
use ZipArchive;

/**
 * Control Management Import V2 Engine (Plan 03 Docs 03 & 04 + OPEN-CF-01 + AUTH-03).
 *
 * Guarantees:
 * - Strictly reuses CmCodeGeneratorService V2 (CF-001, {TEAM_PREFIX}-SC-001, CM-0001).
 * - Gap A: Exact case-insensitive team.prefix resolution, fail-closed on unknown/ambiguous/INACTIVE/NULL-prefix.
 * - Gap B: Deterministic lock ordering (CF external_source_id ASC, SC primary_team_id ASC + external_source_id ASC,
 *          CM external_source_id ASC / legacy_fc_id ASC, M:N parent_id ASC + child_id ASC) + 3x deadlock retry.
 * - DEC-IMP-02: Normalized cm_external_source_map (zero ALTER on core catalog).
 * - DEC-IMP-03: Read-only Preview (0 DB writes, 0 code allocations) + idempotent REUSE_EXISTING / SKIP.
 * - DEC-IMP-06: New SC & CM enter 'draft' under Maker-Checker GOV-CM-06.
 * - AUTH-03: Changed source -> CONFLICT (automatic_overwrite=false, automatic_new_record=false, manual resolution).
 * - OPEN-CF-01: Preserves cm_control_families.lifecycle_status ENUM('active','inactive','archived') with OCC +
 *               Governance Admin server-side check + cm_audit_log (no 'draft' enum, no schema migration).
 * - Zero Client Trust: Ignores any client-supplied actor_user_id/role/permissions/approval_status/lifecycle_status.
 */
final class CmHierarchyImportService
{
    public const MAX_FILE_BYTES = 5242880; // 5 MB
    public const PREVIEW_TOKEN_TTL_SECONDS = 1800; // 30 minutes (OBS-01)
    public const MAX_ROWS_PER_SHEET = 3000;
    public const MAX_TOTAL_ROWS = 5000;
    public const MAX_ZIP_UNCOMPRESSED_BYTES = 26214400; // 25 MB
    public const MAX_ZIP_ENTRIES = 50;

    /**
     * Neutralize spreadsheet formula injection characters (=, +, -, @, \t, \r).
     */
    public static function neutralizeFormula(?string $value): string
    {
        $s = (string) ($value ?? '');
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $s;
        }
        return $s;
    }

    /**
     * Strip untrusted client-supplied privilege/identity/status fields.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function sanitizeClientRow(array $row): array
    {
        $forbidden = [
            'actor_user_id', 'created_by', 'updated_by', 'resolved_by', 'approved_by',
            'role', 'roles', 'permissions', 'is_admin', 'governance_admin',
            'approval_status', 'lifecycle_status', 'status',
        ];
        foreach ($forbidden as $k) {
            unset($row[$k]);
        }
        foreach ($row as $k => $v) {
            if (is_string($v)) {
                $row[$k] = trim(self::neutralizeFormula($v));
            }
        }
        return $row;
    }

    /**
     * Validate uploaded file against size, extension, MIME, and zip-bomb controls (Doc 03 §4).
     *
     * @param array{name:string,tmp_name:string,size:int,error:int} $file
     */
    public static function validateUploadedFile(array $file, bool $requireIsUploadedFile = true): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new CmValidationException('Upload error code: ' . (int) ($file['error'] ?? -1));
        }
        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath)) {
            throw new CmValidationException('Uploaded file is missing.');
        }
        if ($requireIsUploadedFile && !is_uploaded_file($tmpPath)) {
            throw new CmValidationException('Invalid upload source.');
        }
        $size = filesize($tmpPath);
        if ($size === false || $size <= 0 || $size > self::MAX_FILE_BYTES) {
            throw new CmValidationException('File size exceeds 5 MB limit or is empty.');
        }
        $name = (string) ($file['name'] ?? '');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            throw new CmValidationException('Unsupported file extension. Allowed: .xlsx, .xls, .csv.');
        }

        // Inspect actual MIME via finfo
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? (string) finfo_file($finfo, $tmpPath) : '';
        if ($finfo) {
            finfo_close($finfo);
        }
        $head = (string) file_get_contents($tmpPath, false, null, 0, 256);
        if (stripos($head, '<?php') !== false || stripos($head, '<!DOCTYPE') !== false || stripos($head, '<!ENTITY') !== false) {
            throw new CmValidationException('Malicious file content rejected.');
        }

        $allowedMimes = [
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
            'xls' => ['application/vnd.ms-excel', 'application/CDFV2', 'application/octet-stream'],
            'csv' => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'],
        ];
        if ($mime !== '' && !in_array($mime, $allowedMimes[$ext], true)) {
            throw new CmValidationException("MIME type mismatch ({$mime}) for .{$ext} file.");
        }

        // Zip-bomb & XXE guard for .xlsx
        if ($ext === 'xlsx') {
            $zip = new ZipArchive();
            if ($zip->open($tmpPath) !== true) {
                throw new CmValidationException('Invalid or corrupted .xlsx archive.');
            }
            $numFiles = $zip->numFiles;
            if ($numFiles > self::MAX_ZIP_ENTRIES) {
                $zip->close();
                throw new CmValidationException('Archive exceeds maximum entry count (50).');
            }
            $totalUncompressed = 0;
            for ($i = 0; $i < $numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    continue;
                }
                $totalUncompressed += (int) ($stat['size'] ?? 0);
                if ($totalUncompressed > self::MAX_ZIP_UNCOMPRESSED_BYTES) {
                    $zip->close();
                    throw new CmValidationException('Archive exceeds maximum uncompressed size (25 MB zip-bomb guard).');
                }
                $entryName = (string) ($stat['name'] ?? '');
                if (str_ends_with(strtolower($entryName), '.xml')) {
                    $xmlContent = (string) $zip->getFromIndex($i, 4096);
                    if (stripos($xmlContent, '<!ENTITY') !== false || stripos($xmlContent, '<!DOCTYPE') !== false) {
                        $zip->close();
                        throw new CmValidationException('XML external entities (XXE) are prohibited.');
                    }
                }
            }
            $zip->close();
        }
        return $ext;
    }

    /**
     * Parse a validated .xlsx/.xls/.csv upload into a canonical Import V2 payload (AUD-02).
     * Never writes to the database; cleans up any temporary copy safely.
     *
     * @param array{name:string,tmp_name:string,size:int,error:int} $file
     * @return array<string,mixed>
     */
    public static function parseSpreadsheetUpload(array $file, bool $requireIsUploadedFile = true): array
    {
        $ext = self::validateUploadedFile($file, $requireIsUploadedFile);
        $tmpPath = (string) $file['tmp_name'];
        $fileName = (string) ($file['name'] ?? 'upload.' . $ext);
        $fileSize = (int) (filesize($tmpPath) ?: 0);
        $fileSha = (string) hash_file('sha256', $tmpPath);

        $vendorAutoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        if ($vendorAutoload && is_file($vendorAutoload)) {
            require_once $vendorAutoload;
        }
        if (!class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) {
            throw new CmValidationException('PhpSpreadsheet is not installed in this environment.');
        }

        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($tmpPath);
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(true);
        }
        $spreadsheet = $reader->load($tmpPath);
        $cfs = [];
        $scs = [];
        $cms = [];

        $excelErrors = ['#N/A', '#REF!', '#VALUE!', '#NAME?', '#DIV/0!', '#NUM!', '#NULL!', '#GETTING_DATA'];
        $readSheetCachedRows = static function (\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws) use ($excelErrors): array {
            $highestRow = $ws->getHighestDataRow();
            $highestCol = $ws->getHighestDataColumn();
            if ($highestRow < 2) {
                return [];
            }
            $highestColIdx = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestCol);
            $rows = [];
            for ($r = 1; $r <= $highestRow; $r++) {
                $rowArr = [];
                for ($c = 1; $c <= $highestColIdx; $c++) {
                    $coord = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c) . $r;
                    $cell = $ws->getCellCollection()->get($coord);
                    if ($cell === null) {
                        $rowArr[] = '';
                        continue;
                    }
                    $raw = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                    if ($raw === null || is_bool($raw)) {
                        $rowArr[] = '';
                        continue;
                    }
                    $str = trim((string) $raw);
                    if ($str !== '' && in_array(strtoupper($str), $excelErrors, true)) {
                        $str = '';
                    }
                    $rowArr[] = $str;
                }
                $rows[] = $rowArr;
            }
            return $rows;
        };

        $sheetNames = $spreadsheet->getSheetNames();
        $mapSheetRowsWithMeta = static function (array $rows): array {
            if (count($rows) < 2) {
                return ['headers' => [], 'rows' => []];
            }
            $rawHeaders = array_shift($rows);
            $headers = [];
            foreach ($rawHeaders as $i => $h) {
                $k = strtolower(trim(preg_replace('/\s+/', '_', (string) $h) ?? ''));
                $headers[$i] = $k;
            }
            $out = [];
            foreach ($rows as $idx => $r) {
                $assoc = [];
                $nonEmpty = false;
                foreach ($headers as $i => $key) {
                    if ($key === '') {
                        continue;
                    }
                    $val = trim((string) ($r[$i] ?? ''));
                    if ($val !== '') {
                        $nonEmpty = true;
                    }
                    $assoc[$key] = $val;
                }
                if ($nonEmpty) {
                    $clean = self::sanitizeClientRow($assoc);
                    $clean['_excel_row_number'] = $idx + 2;
                    $out[] = $clean;
                }
            }
            return ['headers' => array_values(array_filter($headers, static fn(string $h): bool => $h !== '')), 'rows' => $out];
        };

        $normalizeScRow = static function (array $r): array {
            if (empty($r['external_source_id'])) {
                $r['external_source_id'] = trim((string) ($r['security_control_id'] ?? $r['control_id'] ?? $r['sc_id'] ?? ''));
            }
            if (empty($r['control_id']) && !empty($r['security_control_id'])) {
                $r['control_id'] = trim((string) $r['security_control_id']);
            }
            if (empty($r['title'])) {
                $r['title'] = trim((string) ($r['security_control'] ?? $r['security_control_name'] ?? $r['control_name'] ?? ''));
            }
            if (empty($r['team_ref']) && empty($r['team_prefix'])) {
                $pfx = trim((string) ($r['prefix_team'] ?? $r['team_code'] ?? ''));
                if ($pfx !== '') {
                    $r['team_prefix'] = $pfx;
                }
            }
            if (isset($r['control_type']) && trim((string) $r['control_type']) === '') {
                unset($r['control_type']);
            }
            return $r;
        };

        $normalizeCmRow = static function (array $r): array {
            if (empty($r['measure_name'])) {
                $r['measure_name'] = trim((string) ($r['control_measure'] ?? $r['measure'] ?? ''));
            }
            if (empty($r['description'])) {
                $desc = trim((string) ($r['control_measure_(en)'] ?? $r['control_measure_en'] ?? ''));
                if ($desc !== '') {
                    $r['description'] = $desc;
                }
            }
            if (empty($r['external_source_id']) && !empty($r['measure_name'])) {
                $scKey = mb_strtolower(trim((string) ($r['security_control_name'] ?? '')), 'UTF-8');
                $cmKey = mb_strtolower(trim((string) $r['measure_name']), 'UTF-8');
                $r['external_source_id'] = 'CM-SRC-' . strtoupper(substr(hash('sha256', $scKey . '|' . $cmKey), 0, 12));
            }
            return $r;
        };

        $rowValidationErrors = [];
        $flatRows = [];

        foreach ($sheetNames as $sName) {
            $normSheet = strtolower(preg_replace('/[^a-z0-9]/i', '', $sName) ?? '');
            $bucket = null;
            if ($normSheet === 'controlfamilies' || $normSheet === 'controlfamily' || $normSheet === 'cf') {
                $bucket = 'cf';
            } elseif ($normSheet === 'securitycontrols' || $normSheet === 'securitycontrol' || $normSheet === 'sc') {
                $bucket = 'sc';
            } elseif ($normSheet === 'controlmeasures' || $normSheet === 'controlmeasure' || $normSheet === 'cm') {
                $bucket = 'cm';
            } elseif (count($sheetNames) === 1) {
                $bucket = 'auto';
            } else {
                // Skip auxiliary/lookup sheets (e.g. Sheet2, Sheet3) unless they contain flat hierarchy headers.
                $wsProbe = $spreadsheet->getSheetByName($sName);
                if (!$wsProbe) {
                    continue;
                }
                $probeRows = $readSheetCachedRows($wsProbe);
                $probeMeta = $mapSheetRowsWithMeta($probeRows);
                $probeHeaders = $probeMeta['headers'];
                $hasFlatSignal = in_array('control_family', $probeHeaders, true)
                    || in_array('control_family_name', $probeHeaders, true)
                    || in_array('security_control_id', $probeHeaders, true)
                    || in_array('control_measure', $probeHeaders, true)
                    || in_array('control_measure_(en)', $probeHeaders, true)
                    || in_array('control_measure_en', $probeHeaders, true);
                if (!$hasFlatSignal) {
                    continue;
                }
                $bucket = 'flat';
            }

            $ws = $spreadsheet->getSheetByName($sName);
            if (!$ws) {
                continue;
            }
            $rows = $readSheetCachedRows($ws);
            $meta = $mapSheetRowsWithMeta($rows);
            $headers = $meta['headers'];
            $mapped = $meta['rows'];
            if ($mapped === []) {
                continue;
            }

            $hasControlMeasureCol = in_array('control_measure', $headers, true);
            $hasControlFamilyCol = in_array('control_family', $headers, true) || in_array('control_family_name', $headers, true);
            $hasScNameCol = in_array('security_control_name', $headers, true);
            $hasScIdCol = in_array('security_control_id', $headers, true);
            $hasCmEnCol = in_array('control_measure_(en)', $headers, true) || in_array('control_measure_en', $headers, true);
            $isDedicatedV2Sheet = in_array('external_source_id', $headers, true)
                && !$hasControlFamilyCol && !$hasScIdCol && !$hasCmEnCol;

            if (!$isDedicatedV2Sheet && ($bucket === 'flat' || $hasControlMeasureCol || $hasControlFamilyCol || $hasScIdCol || $hasCmEnCol)) {
                // Enforce all 5 mandatory columns for flat hierarchy import
                $missingHeaders = [];
                if (!$hasControlFamilyCol) {
                    $missingHeaders[] = 'Control Family';
                }
                if (!$hasScNameCol) {
                    $missingHeaders[] = 'Security Control Name';
                }
                if (!$hasScIdCol) {
                    $missingHeaders[] = 'Security Control ID';
                }
                if (!$hasControlMeasureCol) {
                    $missingHeaders[] = 'Control Measure';
                }
                if (!$hasCmEnCol) {
                    $missingHeaders[] = 'Control Measure (EN)';
                }
                if ($missingHeaders !== []) {
                    throw new CmValidationException(
                        "Sheet '{$sName}' is missing required column(s): " . implode(', ', $missingHeaders)
                        . '. Required columns: Control Family, Security Control Name, Security Control ID, Control Measure, Control Measure (EN).'
                    );
                }
                foreach ($mapped as $row) {
                    $rowNum = (int) ($row['_excel_row_number'] ?? 0);
                    $cfVal = trim((string) ($row['control_family'] ?? $row['control_family_name'] ?? ''));
                    $scNameVal = trim((string) ($row['security_control_name'] ?? ''));
                    $scIdVal = trim((string) ($row['security_control_id'] ?? ''));
                    $cmVal = trim((string) ($row['control_measure'] ?? ''));
                    $cmEnVal = trim((string) ($row['control_measure_(en)'] ?? $row['control_measure_en'] ?? ''));

                    $missingFields = [];
                    if ($cfVal === '') {
                        $missingFields[] = 'Control Family';
                    }
                    if ($scNameVal === '') {
                        $missingFields[] = 'Security Control Name';
                    }
                    if ($scIdVal === '') {
                        $missingFields[] = 'Security Control ID';
                    }
                    if ($cmVal === '') {
                        $missingFields[] = 'Control Measure';
                    }
                    if ($cmEnVal === '') {
                        $missingFields[] = 'Control Measure (EN)';
                    }
                    if ($missingFields !== []) {
                        $rowValidationErrors[] = [
                            'sheet_name' => $sName,
                            'row_number' => $rowNum,
                            'external_source_id' => $scIdVal !== '' ? $scIdVal : ("ROW-{$rowNum}"),
                            'message' => "Row {$rowNum} is missing required field(s): " . implode(', ', $missingFields) . '.',
                        ];
                        continue;
                    }
                    $flatRows[] = $row;
                    $cms[] = $normalizeCmRow($row);
                }
                continue;
            }

            if ($bucket === 'auto') {
                $first = $mapped[0];
                if (isset($first['family_name'])) {
                    $bucket = 'cf';
                } elseif (isset($first['measure_name']) || isset($first['control_measure'])) {
                    $bucket = 'cm';
                } else {
                    $bucket = 'sc';
                }
            }

            if ($bucket === 'cf') {
                $cfs = array_merge($cfs, $mapped);
            } elseif ($bucket === 'sc') {
                foreach ($mapped as $row) {
                    $scs[] = $normalizeScRow($row);
                }
            } elseif ($bucket === 'cm') {
                foreach ($mapped as $row) {
                    $cms[] = $normalizeCmRow($row);
                }
            }
        }

        // Cross-link hierarchy when flat business template columns (Control Family, Security Control Name, Security Control ID) are used
        $scTitleToExtId = [];
        foreach ($scs as $sc) {
            $tKey = mb_strtolower(trim((string) ($sc['title'] ?? '')), 'UTF-8');
            $eId = trim((string) ($sc['external_source_id'] ?? ''));
            if ($tKey !== '' && $eId !== '' && !isset($scTitleToExtId[$tKey])) {
                $scTitleToExtId[$tKey] = $eId;
            }
        }

        $scTitleToFamilyName = [];
        $derivedFamilies = [];
        $derivedScs = [];
        foreach ($cms as $idx => $cm) {
            $scNameVal = trim((string) ($cm['security_control_name'] ?? ''));
            $scNameKey = mb_strtolower($scNameVal, 'UTF-8');
            $scIdVal = trim((string) ($cm['security_control_id'] ?? ''));
            $famName = trim((string) ($cm['control_family'] ?? $cm['control_family_name'] ?? ''));
            $famExtId = '';

            if ($famName !== '') {
                $famKey = mb_strtolower($famName, 'UTF-8');
                if (!isset($derivedFamilies[$famKey])) {
                    $derivedFamilies[$famKey] = [
                        'external_source_id' => 'CF-SRC-' . strtoupper(substr(hash('sha256', $famKey), 0, 10)),
                        'family_name' => $famName,
                    ];
                }
                $famExtId = $derivedFamilies[$famKey]['external_source_id'];
                if ($scNameKey !== '' && !isset($scTitleToFamilyName[$scNameKey])) {
                    $scTitleToFamilyName[$scNameKey] = $famExtId;
                }
            }

            if ($scIdVal !== '' && $scNameVal !== '') {
                $scExtId = 'SC-SRC-' . strtoupper(substr(hash('sha256', $scNameKey), 0, 12));
                if (!isset($derivedScs[$scNameKey])) {
                    $teamRef = trim((string) ($cm['team_ref'] ?? $cm['team_prefix'] ?? $cm['primary_team_owner'] ?? $cm['prefix_team'] ?? $cm['team_code'] ?? $scIdVal));
                    $scRec = [
                        'external_source_id' => $scExtId,
                        'control_id' => '',
                        'code_format' => 'TEAM_PREFIX_4',
                        'title' => $scNameVal,
                        'team_ref' => $teamRef,
                        'team_prefix' => $teamRef,
                        'parent_family_ext_id' => $famExtId,
                        'parent_family_ext_ids' => $famExtId !== '' ? [$famExtId] : [],
                        'allow_pending_ownership' => false,
                    ];
                    if (!empty($cm['framework'])) {
                        $scRec['framework'] = trim((string) $cm['framework']);
                    }
                    if (!empty($cm['domain'])) {
                        $scRec['domain'] = trim((string) $cm['domain']);
                    }
                    if (!empty($cm['control_type'])) {
                        $scRec['control_type'] = trim((string) $cm['control_type']);
                    }
                    $derivedScs[$scNameKey] = $scRec;
                } elseif ($famExtId !== '' && !in_array($famExtId, $derivedScs[$scNameKey]['parent_family_ext_ids'], true)) {
                    $derivedScs[$scNameKey]['parent_family_ext_ids'][] = $famExtId;
                }
                if (empty($cm['parent_sc_ext_id'])) {
                    $cms[$idx]['parent_sc_ext_id'] = $scExtId;
                }
            } elseif (empty($cm['parent_sc_ext_id']) && $scNameKey !== '' && isset($scTitleToExtId[$scNameKey])) {
                $cms[$idx]['parent_sc_ext_id'] = $scTitleToExtId[$scNameKey];
            }
        }

        if ($scs === [] && $derivedScs !== []) {
            $scs = array_values($derivedScs);
        }

        if ($cfs === [] && $derivedFamilies !== []) {
            $cfs = array_values($derivedFamilies);
            foreach ($scs as $idx => $sc) {
                if (empty($sc['parent_family_ext_id'])) {
                    $tKey = mb_strtolower(trim((string) ($sc['title'] ?? '')), 'UTF-8');
                    if ($tKey !== '' && isset($scTitleToFamilyName[$tKey])) {
                        $scs[$idx]['parent_family_ext_id'] = $scTitleToFamilyName[$tKey];
                    }
                }
            }
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return [
            'import_mode' => 'FULL_HIERARCHY',
            'source_system' => strtoupper($ext) . '_UPLOAD_V2',
            'file_name' => $fileName,
            'file_size_bytes' => $fileSize,
            'file_sha256' => $fileSha,
            'control_families' => $cfs,
            'security_controls' => $scs,
            'control_measures' => $cms,
            'row_validation_errors' => $rowValidationErrors,
        ];
    }

    /**
     * Gap A: Resolve Team strictly by (1) exact case-insensitive team.prefix, (2) numeric team.value,
     * (3) unambiguous normalized team.name. Fails closed on unknown, ambiguous, INACTIVE, or NULL-prefix Teams.
     *
     * @return array{id:int,name:string,prefix:string}
     */
    public static function resolveActiveTeam(PDO $db, string $teamRef): array
    {
        $raw = trim($teamRef);
        if ($raw === '') {
            throw new CmValidationException('Team reference is required for Security Control import.');
        }

        $hasStatusCol = self::columnExists($db, 'team', 'status');
        $statusSelect = $hasStatusCol ? ', status' : ", 'ACTIVE' AS status";
        $rows = $db->query("SELECT value AS id, name, prefix{$statusSelect} FROM team")->fetchAll(PDO::FETCH_ASSOC);

        $normalizeTeamName = static function (string $s): string {
            $n = mb_strtolower(CmCanonicalJsonService::normalizeString(preg_replace('/\s+/u', ' ', $s) ?? $s), 'UTF-8');
            return strtr($n, [
                'oá' => 'óa', 'oà' => 'òa', 'oả' => 'ỏa', 'oã' => 'õa', 'oạ' => 'ọa',
                'oé' => 'óe', 'oè' => 'òe', 'oẻ' => 'ỏe', 'oẽ' => 'õe', 'oẹ' => 'ọe',
                'uý' => 'úy', 'uỳ' => 'ùy', 'uỷ' => 'ủy', 'uỹ' => 'ũy', 'uỵ' => 'ụy',
            ]);
        };

        $byPrefix = [];
        $byId = [];
        $byName = [];
        foreach ($rows as $r) {
            $id = (int) ($r['id'] ?? 0);
            $name = trim((string) ($r['name'] ?? ''));
            $prefix = $r['prefix'] !== null ? strtoupper(trim((string) $r['prefix'])) : '';
            $status = strtoupper(trim((string) ($r['status'] ?? 'ACTIVE')));
            $rec = ['id' => $id, 'name' => $name, 'prefix' => $prefix, 'status' => $status];
            if ($prefix !== '') {
                $byPrefix[$prefix][] = $rec;
            }
            $byId[$id] = $rec;
            if ($name !== '') {
                $normName = $normalizeTeamName($name);
                $byName[$normName][] = $rec;
            }
        }

        $matched = null;
        $upper = strtoupper($raw);
        if (isset($byPrefix[$upper])) {
            if (count($byPrefix[$upper]) > 1) {
                throw new CmValidationException("Ambiguous team prefix: {$raw}");
            }
            $matched = $byPrefix[$upper][0];
        } elseif (ctype_digit($raw) && isset($byId[(int) $raw])) {
            $matched = $byId[(int) $raw];
        } else {
            $norm = $normalizeTeamName($raw);
            if (isset($byName[$norm])) {
                if (count($byName[$norm]) > 1) {
                    throw new CmValidationException("Ambiguous team name: {$raw}");
                }
                $matched = $byName[$norm][0];
            }
        }

        if ($matched === null) {
            throw new CmValidationException("Unknown Team reference: {$raw}");
        }
        if ($matched['status'] !== 'ACTIVE') {
            throw new CmValidationException("Team '{$matched['name']}' (ID {$matched['id']}) is INACTIVE.");
        }
        if ($matched['prefix'] === '') {
            throw new CmValidationException("Team '{$matched['name']}' (ID {$matched['id']}) has no assigned Team Prefix.");
        }
        return ['id' => $matched['id'], 'name' => $matched['name'], 'prefix' => $matched['prefix']];
    }

    /**
     * Strictly Read-Only Preview (DEC-IMP-03, QA-02: 0 DB writes, 0 sequence allocations).
     *
     * @param array{
     *   import_mode?:string,
     *   source_system?:string,
     *   control_families?:array<int,array<string,mixed>>,
     *   security_controls?:array<int,array<string,mixed>>,
     *   control_measures?:array<int,array<string,mixed>>,
     *   legacy_measure_bindings?:array<int,array<string,mixed>>,
     *   associations?:array<int,array<string,mixed>>
     * } $payload
     * @return array<string,mixed>
     */
    public static function preview(PDO $db, array $payload, int $actorUserId): array
    {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }

        $sourceSystem = strtoupper(trim((string) ($payload['source_system'] ?? 'EXCEL_V2')));
        $importMode = strtoupper(trim((string) ($payload['import_mode'] ?? 'FULL_HIERARCHY')));
        $cfs = is_array($payload['control_families'] ?? null) ? $payload['control_families'] : [];
        $scs = is_array($payload['security_controls'] ?? null) ? $payload['security_controls'] : [];
        $cms = is_array($payload['control_measures'] ?? null) ? $payload['control_measures'] : [];
        $legBinds = is_array($payload['legacy_measure_bindings'] ?? null) ? $payload['legacy_measure_bindings'] : [];
        $assocs = is_array($payload['associations'] ?? null) ? $payload['associations'] : [];

        if (count($cfs) > self::MAX_ROWS_PER_SHEET || count($scs) > self::MAX_ROWS_PER_SHEET || count($cms) > self::MAX_ROWS_PER_SHEET) {
            throw new CmValidationException('Sheet exceeds maximum ' . self::MAX_ROWS_PER_SHEET . ' rows.');
        }
        if ((count($cfs) + count($scs) + count($cms) + count($legBinds) + count($assocs)) > self::MAX_TOTAL_ROWS) {
            throw new CmValidationException('Import exceeds maximum ' . number_format(self::MAX_TOTAL_ROWS) . ' total items.');
        }

        $items = [];
        $counts = [
            'total_items' => 0,
            'create_new' => 0,
            'reuse_existing' => 0,
            'bind_existing' => 0,
            'associate' => 0,
            'conflict' => 0,
            'skip' => 0,
            'error' => 0,
        ];

        $extStmt = $db->prepare(
            "SELECT id, internal_entity_id, source_content_hash FROM cm_external_source_map
             WHERE source_system = :sys AND source_entity_type = :etype AND external_source_id = :ext AND mapping_status = 'ACTIVE'
             LIMIT 1"
        );

        $rowValErrors = is_array($payload['row_validation_errors'] ?? null) ? $payload['row_validation_errors'] : [];
        foreach ($rowValErrors as $ve) {
            $items[] = self::buildItem(
                (string) ($ve['sheet_name'] ?? 'ControlMeasures'),
                (int) ($ve['row_number'] ?? 0),
                'CONTROL_MEASURE',
                (string) ($ve['external_source_id'] ?? ''),
                'ERROR',
                null,
                null,
                null,
                'REQUIRED_FIELD_MISSING',
                (string) ($ve['message'] ?? 'Missing required field(s).')
            );
            $counts['error']++;
        }

        $seenCfExt = [];
        foreach ($cfs as $idx => $rawRow) {
            $row = self::sanitizeClientRow($rawRow);
            $extId = trim((string) ($row['external_source_id'] ?? ''));
            $name = trim((string) ($row['family_name'] ?? ''));
            $rowNum = $idx + 2;
            if ($extId === '' || $name === '') {
                $items[] = self::buildItem('ControlFamilies', $rowNum, 'CONTROL_FAMILY', $extId, 'ERROR', null, null, null, 'VALIDATION_ERROR', 'external_source_id and family_name are required.');
                $counts['error']++;
                continue;
            }
            $seenCfExt[$extId] = true;
            $hash = CmCanonicalJsonService::hashImportSource('CONTROL_FAMILY', $row);
            $extStmt->execute([':sys' => $sourceSystem, ':etype' => 'CONTROL_FAMILY', ':ext' => $extId]);
            $existing = $extStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $intId = (int) $existing['internal_entity_id'];
                if ((string) $existing['source_content_hash'] === $hash) {
                    $items[] = self::buildItem('ControlFamilies', $rowNum, 'CONTROL_FAMILY', $extId, 'REUSE_EXISTING', $intId, null, $hash);
                    $counts['reuse_existing']++;
                } else {
                    $rv = self::fetchRowVersion($db, 'cm_control_families', $intId);
                    $cur = self::fetchCatalogSnapshot($db, 'CONTROL_FAMILY', $intId);
                    $items[] = self::buildItem('ControlFamilies', $rowNum, 'CONTROL_FAMILY', $extId, 'CONFLICT', $intId, $rv, $hash, null, null, $cur, $row);
                    $counts['conflict']++;
                }
            } else {
                $items[] = self::buildItem('ControlFamilies', $rowNum, 'CONTROL_FAMILY', $extId, 'CREATE_NEW', null, null, $hash, null, null, null, $row);
                $counts['create_new']++;
            }
        }

        $seenScExt = [];
        $dupCodeStmt = $db->prepare('SELECT id, status, approval_status FROM ce_control_library WHERE control_id = :code LIMIT 1');
        foreach ($scs as $idx => $rawRow) {
            $row = self::sanitizeClientRow($rawRow);
            $extId = trim((string) ($row['external_source_id'] ?? ''));
            $title = trim((string) ($row['title'] ?? ''));
            $explicitControlId = trim((string) ($row['control_id'] ?? ''));
            $teamRef = trim((string) ($row['team_ref'] ?? $row['team_prefix'] ?? $row['primary_team_owner'] ?? ''));
            $allowPendingOwnership = !empty($row['allow_pending_ownership']) && $explicitControlId !== '';
            $rowNum = $idx + 2;
            if ($extId === '' || $title === '') {
                $items[] = self::buildItem('SecurityControls', $rowNum, 'SECURITY_CONTROL', $extId, 'ERROR', null, null, null, 'VALIDATION_ERROR', 'external_source_id and title are required.');
                $counts['error']++;
                continue;
            }
            // Block Enterprise Control / Legacy Control spoofing as Security Control import candidate
            $srcKind = strtoupper(trim((string) ($row['source_entity_kind'] ?? '')));
            if ($srcKind === 'ENTERPRISE_CONTROL' || $srcKind === 'LEGACY_CONTROL') {
                $items[] = self::buildItem('SecurityControls', $rowNum, 'SECURITY_CONTROL', $extId, 'ERROR', null, null, null, 'FORBIDDEN_CANDIDATE', "{$srcKind} cannot be imported as a Security Control.");
                $counts['error']++;
                continue;
            }
            if ($teamRef !== '' || !$allowPendingOwnership) {
                try {
                    $team = self::resolveActiveTeam($db, $teamRef);
                    $row['primary_team_id'] = $team['id'];
                    $row['resolved_team_prefix'] = $team['prefix'];
                } catch (CmValidationException $e) {
                    $items[] = self::buildItem('SecurityControls', $rowNum, 'SECURITY_CONTROL', $extId, 'ERROR', null, null, null, 'TEAM_RESOLUTION_FAILED', $e->getMessage());
                    $counts['error']++;
                    continue;
                }
            } else {
                $row['primary_team_id'] = 0;
                $row['resolved_team_prefix'] = '';
                $row['allow_pending_ownership'] = true;
            }
            $seenScExt[$extId] = true;
            $hash = CmCanonicalJsonService::hashImportSource('SECURITY_CONTROL', $row);
            $extStmt->execute([':sys' => $sourceSystem, ':etype' => 'SECURITY_CONTROL', ':ext' => $extId]);
            $existing = $extStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $intId = (int) $existing['internal_entity_id'];
                if ((string) $existing['source_content_hash'] === $hash) {
                    $items[] = self::buildItem('SecurityControls', $rowNum, 'SECURITY_CONTROL', $extId, 'REUSE_EXISTING', $intId, null, $hash, null, null, null, $row);
                    $counts['reuse_existing']++;
                } else {
                    $rv = self::fetchRowVersion($db, 'ce_control_library', $intId);
                    $cur = self::fetchCatalogSnapshot($db, 'SECURITY_CONTROL', $intId);
                    $items[] = self::buildItem('SecurityControls', $rowNum, 'SECURITY_CONTROL', $extId, 'CONFLICT', $intId, $rv, $hash, null, null, $cur, $row);
                    $counts['conflict']++;
                }
            } else {
                if ($explicitControlId !== '') {
                    $dupCodeStmt->execute([':code' => $explicitControlId]);
                    $dupRow = $dupCodeStmt->fetch(PDO::FETCH_ASSOC);
                    if ($dupRow) {
                        $items[] = self::buildItem(
                            'SecurityControls',
                            $rowNum,
                            'SECURITY_CONTROL',
                            $extId,
                            'ERROR',
                            (int) $dupRow['id'],
                            null,
                            $hash,
                            'CONTROL_ID_ALREADY_EXISTS',
                            "Security Control ID '{$explicitControlId}' already exists in ce_control_library (id=#{$dupRow['id']}, status={$dupRow['status']}/{$dupRow['approval_status']})."
                        );
                        $counts['error']++;
                        continue;
                    }
                }
                $items[] = self::buildItem('SecurityControls', $rowNum, 'SECURITY_CONTROL', $extId, 'CREATE_NEW', null, null, $hash, null, null, null, $row);
                $counts['create_new']++;
            }
        }

        $existingCmByName = [];
        $cmNameStmt = $db->query('SELECT id, measure_code, measure_name FROM cm_measure_catalog');
        if ($cmNameStmt) {
            foreach ($cmNameStmt->fetchAll(PDO::FETCH_ASSOC) as $cmRow) {
                $nk = mb_strtolower(trim((string) ($cmRow['measure_name'] ?? '')), 'UTF-8');
                if ($nk !== '' && !isset($existingCmByName[$nk])) {
                    $existingCmByName[$nk] = [
                        'id' => (int) $cmRow['id'],
                        'measure_code' => (string) ($cmRow['measure_code'] ?? ''),
                        'source' => 'cm_measure_catalog',
                    ];
                }
            }
        }
        $fcNameStmt = $db->query("SELECT id, control_number, short_name FROM framework_controls WHERE deleted = 0 AND control_origin = 'cm_import_v2'");
        if ($fcNameStmt) {
            foreach ($fcNameStmt->fetchAll(PDO::FETCH_ASSOC) as $fcRow) {
                $nk = mb_strtolower(trim((string) ($fcRow['short_name'] ?? '')), 'UTF-8');
                if ($nk !== '' && !isset($existingCmByName[$nk])) {
                    $existingCmByName[$nk] = [
                        'id' => (int) $fcRow['id'],
                        'measure_code' => (string) ($fcRow['control_number'] ?? ('Legacy#' . $fcRow['id'])),
                        'source' => 'framework_controls',
                    ];
                }
            }
        }
        $seenCmNames = [];

        foreach ($cms as $idx => $rawRow) {
            $row = self::sanitizeClientRow($rawRow);
            $extId = trim((string) ($row['external_source_id'] ?? ''));
            $name = trim((string) ($row['measure_name'] ?? ''));
            $rowNum = (int) ($row['_excel_row_number'] ?? ($idx + 2));
            if ($extId === '' || $name === '') {
                $items[] = self::buildItem('ControlMeasures', $rowNum, 'CONTROL_MEASURE', $extId, 'ERROR', null, null, null, 'VALIDATION_ERROR', 'external_source_id and measure_name are required.');
                $counts['error']++;
                continue;
            }
            $normName = mb_strtolower($name, 'UTF-8');
            if (isset($existingCmByName[$normName])) {
                $ex = $existingCmByName[$normName];
                $items[] = self::buildItem(
                    'ControlMeasures',
                    $rowNum,
                    'CONTROL_MEASURE',
                    $extId,
                    'ERROR',
                    $ex['id'],
                    null,
                    null,
                    'CONTROL_MEASURE_ALREADY_EXISTS',
                    "Control Measure '{$name}' already exists in system ({$ex['measure_code']}, id=#{$ex['id']}). Duplicate Control Measure import is blocked."
                );
                $counts['error']++;
                continue;
            }
            if (isset($seenCmNames[$normName])) {
                $items[] = self::buildItem(
                    'ControlMeasures',
                    $rowNum,
                    'CONTROL_MEASURE',
                    $extId,
                    'ERROR',
                    null,
                    null,
                    null,
                    'DUPLICATE_CONTROL_MEASURE_IN_FILE',
                    "Duplicate Control Measure '{$name}' in import file (first seen at row {$seenCmNames[$normName]})."
                );
                $counts['error']++;
                continue;
            }
            $seenCmNames[$normName] = $rowNum;

            $hash = CmCanonicalJsonService::hashImportSource('CONTROL_MEASURE', $row);
            $extStmt->execute([':sys' => $sourceSystem, ':etype' => 'CONTROL_MEASURE', ':ext' => $extId]);
            $existing = $extStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $intId = (int) $existing['internal_entity_id'];
                if ((string) $existing['source_content_hash'] === $hash) {
                    $items[] = self::buildItem('ControlMeasures', $rowNum, 'CONTROL_MEASURE', $extId, 'REUSE_EXISTING', $intId, null, $hash, null, null, null, $row);
                    $counts['reuse_existing']++;
                } else {
                    $rv = self::fetchRowVersion($db, 'cm_measure_catalog', $intId);
                    $cur = self::fetchCatalogSnapshot($db, 'CONTROL_MEASURE', $intId);
                    $items[] = self::buildItem('ControlMeasures', $rowNum, 'CONTROL_MEASURE', $extId, 'CONFLICT', $intId, $rv, $hash, null, null, $cur, $row);
                    $counts['conflict']++;
                }
            } else {
                $items[] = self::buildItem('ControlMeasures', $rowNum, 'CONTROL_MEASURE', $extId, 'CREATE_NEW', null, null, $hash, null, null, null, $row);
                $counts['create_new']++;
            }
        }

        // Internal Legacy Measure binding eligibility (DEC-ARCH-02 Option B — server-side validation)
        foreach ($legBinds as $idx => $rawRow) {
            $fcId = (int) ($rawRow['legacy_framework_control_id'] ?? 0);
            $scId = (int) ($rawRow['security_control_id'] ?? 0);
            $rowNum = $idx + 1;
            $regStmt = $db->prepare('SELECT id, lifecycle_status, classification, mapping_eligible FROM cm_legacy_control_registry WHERE framework_control_id = :fcid LIMIT 1');
            $regStmt->execute([':fcid' => $fcId]);
            $reg = $regStmt->fetch(PDO::FETCH_ASSOC);
            if (!$reg) {
                $items[] = self::buildItem('LegacyBindings', $rowNum, 'CONTROL_MEASURE', "LEGACY:{$fcId}", 'ERROR', null, null, null, 'LEGACY_NOT_FOUND', "Legacy Control #{$fcId} not found in registry.");
                $counts['error']++;
                continue;
            }
            if ((int) ($reg['mapping_eligible'] ?? 0) !== 1 || strtoupper((string) ($reg['lifecycle_status'] ?? '')) === 'ARCHIVED') {
                $items[] = self::buildItem('LegacyBindings', $rowNum, 'CONTROL_MEASURE', "LEGACY:{$fcId}", 'SKIP', $fcId, null, null, 'INELIGIBLE_LEGACY', "Legacy Control #{$fcId} is ineligible ({$reg['lifecycle_status']}/{$reg['classification']}).");
                $counts['skip']++;
                continue;
            }
            $items[] = self::buildItem('LegacyBindings', $rowNum, 'CONTROL_MEASURE', "LEGACY:{$fcId}", 'BIND_EXISTING', $fcId, null, null, null, null, null, [
                'legacy_framework_control_id' => $fcId,
                'security_control_id' => $scId,
                'parent_sc_ext_id' => trim((string) ($rawRow['parent_sc_ext_id'] ?? '')),
            ]);
            $counts['bind_existing']++;
        }

        $counts['total_items'] = count($items);
        $previewToken = self::computePreviewToken($importMode, $sourceSystem, $counts, $items);
        $dbNow = (int) $db->query('SELECT UNIX_TIMESTAMP(NOW())')->fetchColumn();
        $expiresAt = $dbNow + self::PREVIEW_TOKEN_TTL_SECONDS;
        $previewProof = self::signPreviewProof($db, $previewToken, $dbNow, $expiresAt, $actorUserId);

        return [
            'import_mode' => $importMode,
            'source_system' => $sourceSystem,
            'preview_token' => $previewToken,
            'preview_proof' => $previewProof,
            'preview_issued_at' => $dbNow,
            'preview_expires_at' => $expiresAt,
            'counts' => $counts,
            'has_conflicts' => $counts['conflict'] > 0,
            'has_errors' => $counts['error'] > 0,
            'items' => $items,
        ];
    }

    /**
     * Derive server-held HMAC key for preview proof tokens (AUD-R1-01).
     * Never hardcoded in source, never client-supplied, zero PHP process-local state.
     */
    private static function derivePreviewProofKey(PDO $db): string
    {
        $envSecret = trim((string) (getenv('CM_PREVIEW_TOKEN_SECRET') ?: ''));
        if ($envSecret !== '') {
            return hash_hmac('sha256', 'CM_IMPORT_V2_PREVIEW_PROOF_KEY_V1', $envSecret, true);
        }
        $inst = '';
        try {
            $v = $db->query("SELECT value FROM settings WHERE name = 'instance_id' LIMIT 1")->fetchColumn();
            $inst = $v !== false ? (string) $v : '';
        } catch (Throwable $ignored) {
            $inst = '';
        }
        $dbName = (string) $db->query('SELECT DATABASE()')->fetchColumn();
        $dbPass = defined('DB_PASSWORD') ? (string) DB_PASSWORD : '';
        $material = "{$dbPass}|{$inst}|{$dbName}";
        if ($material === '||') {
            throw new CmValidationException('PREVIEW_PROOF_KEY_UNAVAILABLE: Server key material unavailable.');
        }
        return hash_hmac('sha256', 'CM_IMPORT_V2_PREVIEW_PROOF_KEY_V1', $material, true);
    }

    /**
     * Generate server-authenticated HMAC-SHA256 proof binding preview_token, DB issuance/expiry timestamps, and actor (AUD-R1-01).
     */
    public static function signPreviewProof(PDO $db, string $previewToken, int $issuedAt, int $expiresAt, int $actorUserId): string
    {
        $key = self::derivePreviewProofKey($db);
        $sig = hash_hmac('sha256', "PREVIEW_PROOF_V1|{$previewToken}|{$issuedAt}|{$expiresAt}|{$actorUserId}", $key);
        return "{$issuedAt}.{$expiresAt}.{$sig}";
    }

    /**
     * Compute deterministic SHA-256 preview token bound to mode, source, counts, content hashes, and parent links (OBS-01).
     *
     * @param array<string,int> $counts
     * @param array<int,array<string,mixed>> $items
     */
    private static function computePreviewToken(string $importMode, string $sourceSystem, array $counts, array $items): string
    {
        return CmCanonicalJsonService::sha256([
            'import_mode' => $importMode,
            'source_system' => $sourceSystem,
            'counts' => $counts,
            'items' => array_map(static fn(array $i): array => [
                'entity_type' => $i['entity_type'],
                'external_source_id' => $i['external_source_id'],
                'operation_type' => $i['operation_type'],
                'source_content_hash' => $i['source_content_hash'],
                'parent_family_ext_id' => (string) ($i['incoming_data']['parent_family_ext_id'] ?? ''),
                'parent_sc_ext_id' => (string) ($i['incoming_data']['parent_sc_ext_id'] ?? ''),
                'security_control_id' => (int) ($i['incoming_data']['security_control_id'] ?? 0),
                'team_prefix' => (string) ($i['incoming_data']['team_prefix'] ?? ''),
            ], $items),
        ]);
    }

    /**
     * Record preview token rejection in cm_audit_log without exposing token contents (OBS-01).
     */
    private static function auditPreviewTokenRejection(PDO $db, ?int $batchId, int $actorUserId, string $reasonCode): void
    {
        try {
            CmAuditService::record($db, 'IMPORT_BATCH', $batchId ?? 0, 'IMPORT_PREVIEW_TOKEN_REJECTED', $actorUserId, null, [
                'reason_code' => $reasonCode,
                'batch_id' => $batchId,
            ], CmAuditService::uuidV4());
        } catch (Throwable $ignored) {
            // Never mask the primary validation failure
        }
    }

    /**
     * Stage a batch that contains AUTH-03 conflicts (AWAITING_CONFLICT_RESOLUTION; 0 catalog writes, 0 V2 codes).
     * Or commit atomically if 0 errors & 0 unresolved conflicts.
     * Enforces mandatory preview_token validation & replay protection (OBS-01).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function commit(PDO $db, array $payload, int $actorUserId, ?int $existingBatchId = null): array
    {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }

        // If committing a previously staged batch with resolved conflicts, finalize that EXACT batch in place (AUD-06 / OBS-01)
        if ($existingBatchId !== null && $existingBatchId > 0) {
            return self::finalizeStagedBatch($db, $payload, $actorUserId, $existingBatchId);
        }

        // OBS-01 / AUD-R1-01: Every fresh commit requires valid 64-hex preview_token AND server-authenticated preview_proof
        // Client-supplied preview_expires_at / preview_issued_at are NEVER trusted.
        $suppliedTok = trim((string) ($payload['preview_token'] ?? ''));
        if ($suppliedTok === '' || !preg_match('/^[a-f0-9]{64}$/i', $suppliedTok)) {
            self::auditPreviewTokenRejection($db, null, $actorUserId, 'PREVIEW_TOKEN_REQUIRED');
            throw new CmValidationException('PREVIEW_TOKEN_REQUIRED: A valid 64-character preview_token is mandatory for commit.');
        }
        $suppliedProof = trim((string) ($payload['preview_proof'] ?? ''));
        if ($suppliedProof === '' || !preg_match('/^(\d+)\.(\d+)\.([a-f0-9]{64})$/i', $suppliedProof, $pm)) {
            self::auditPreviewTokenRejection($db, null, $actorUserId, 'PREVIEW_PROOF_REQUIRED');
            throw new CmValidationException('PREVIEW_PROOF_REQUIRED: A server-signed preview_proof is mandatory for commit.');
        }
        $proofIssuedAt = (int) $pm[1];
        $proofExpiresAt = (int) $pm[2];
        $proofSig = strtolower($pm[3]);

        $preview = self::preview($db, $payload, $actorUserId);
        if ($preview['has_errors']) {
            $errSamples = [];
            foreach ($preview['items'] as $it) {
                if (($it['operation_type'] ?? '') === 'ERROR') {
                    $errSamples[] = '[' . ($it['sheet_name'] ?? '?') . ' row ' . ($it['row_number'] ?? '?') . ' | ' . ($it['error_code'] ?? 'ERROR') . '] ' . ($it['error_message'] ?? '');
                    if (count($errSamples) >= 5) {
                        break;
                    }
                }
            }
            $errCnt = (int) ($preview['counts']['error'] ?? count($errSamples));
            $detail = $errSamples !== [] ? (' Sample: ' . implode(' ; ', $errSamples)) : '';
            throw new CmValidationException("Import validation failed ({$errCnt} ERROR row(s)); fix all ERROR rows before commit.{$detail}");
        }

        // Constant-time comparison against server-recomputed preview_token (detects content/disposition drift)
        if (!hash_equals($preview['preview_token'], strtolower($suppliedTok))) {
            self::auditPreviewTokenRejection($db, null, $actorUserId, 'PREVIEW_TOKEN_MISMATCH');
            throw new CmValidationException('PREVIEW_TOKEN_MISMATCH: Submitted preview_token does not match current payload preview.');
        }

        // Verify server-authenticated HMAC-SHA256 preview_proof before trusting timestamps (AUD-R1-01)
        $expectedProof = self::signPreviewProof($db, $preview['preview_token'], $proofIssuedAt, $proofExpiresAt, $actorUserId);
        $expectedSig = substr($expectedProof, strrpos($expectedProof, '.') + 1);
        if (($proofExpiresAt - $proofIssuedAt) !== self::PREVIEW_TOKEN_TTL_SECONDS || !hash_equals($expectedSig, $proofSig)) {
            self::auditPreviewTokenRejection($db, null, $actorUserId, 'PREVIEW_PROOF_INVALID');
            throw new CmValidationException('PREVIEW_PROOF_INVALID: Server authentication of preview_proof failed.');
        }

        // Enforce unified 1800s TTL using authoritative DB clock (1799s=VALID, 1800s=EXPIRED, 1801s=EXPIRED)
        $nowDb = (int) $db->query('SELECT UNIX_TIMESTAMP(NOW())')->fetchColumn();
        if ($proofIssuedAt > ($nowDb + 5)) {
            self::auditPreviewTokenRejection($db, null, $actorUserId, 'PREVIEW_PROOF_INVALID');
            throw new CmValidationException('PREVIEW_PROOF_INVALID: Preview issuance timestamp is in the future.');
        }
        if (($nowDb - $proofIssuedAt) >= self::PREVIEW_TOKEN_TTL_SECONDS || $nowDb >= $proofExpiresAt) {
            self::auditPreviewTokenRejection($db, null, $actorUserId, 'PREVIEW_TOKEN_EXPIRED');
            throw new CmValidationException('PREVIEW_TOKEN_EXPIRED: Preview token has expired; run Preview again.');
        }

        // Cross-batch replay check: reject reuse of a token already consumed by a prior batch when mutating operations exist
        $mutatingOps = (int) ($preview['counts']['create_new'] ?? 0) + (int) ($preview['counts']['conflict'] ?? 0) + (int) ($preview['counts']['bind_existing'] ?? 0);
        if ($mutatingOps > 0) {
            $repStmt = $db->prepare("SELECT id FROM cm_import_batches WHERE preview_token = :tok AND status IN ('COMPLETED','AWAITING_CONFLICT_RESOLUTION') LIMIT 1");
            $repStmt->execute([':tok' => strtolower($suppliedTok)]);
            if ($repStmt->fetchColumn() !== false) {
                self::auditPreviewTokenRejection($db, null, $actorUserId, 'PREVIEW_TOKEN_REPLAY');
                throw new CmValidationException('PREVIEW_TOKEN_REPLAY: Preview token was already consumed by another batch.');
            }
        }

        $operationId = CmAuditService::uuidV4();
        $sourceSystem = (string) $preview['source_system'];
        $importMode = (string) $preview['import_mode'];
        $fileName = isset($payload['file_name']) ? substr((string) $payload['file_name'], 0, 255) : null;
        $fileSize = isset($payload['file_size_bytes']) ? (int) $payload['file_size_bytes'] : null;
        $fileSha = isset($payload['file_sha256']) ? substr((string) $payload['file_sha256'], 0, 64) : null;

        // AUTH-03: If any CONFLICT exists and not already resolved in an existing batch, stage AWAITING_CONFLICT_RESOLUTION (0 catalog writes!)
        if ($preview['has_conflicts'] && $existingBatchId === null) {
            $ownTx = !$db->inTransaction();
            if ($ownTx) {
                $db->beginTransaction();
            }
            try {
                $batchId = self::insertBatch($db, $operationId, $importMode, $sourceSystem, $fileName, $fileSize, $fileSha, $preview['preview_token'], 'AWAITING_CONFLICT_RESOLUTION', $preview['counts'], $actorUserId);
                $itemIds = [];
                $stagedItems = [];
                foreach ($preview['items'] as $it) {
                    $itemStatus = $it['operation_type'] === 'CONFLICT' ? 'AWAITING_RESOLUTION' : 'PENDING';
                    $iid = self::insertBatchItem($db, $batchId, $it, $itemStatus, null);
                    $itemIds[] = $iid;
                    $it['item_id'] = $iid;
                    $stagedItems[] = $it;
                }
                CmAuditService::record($db, 'IMPORT_BATCH', $batchId, 'IMPORT_CONFLICT_STAGED', $actorUserId, null, [
                    'operation_id' => $operationId,
                    'conflict_count' => $preview['counts']['conflict'],
                    'automatic_overwrite' => false,
                    'automatic_new_record' => false,
                ], $operationId);
                if ($ownTx) {
                    $db->commit();
                }
                return [
                    'batch_id' => $batchId,
                    'operation_id' => $operationId,
                    'status' => 'AWAITING_CONFLICT_RESOLUTION',
                    'preview_token' => $preview['preview_token'],
                    'automatic_overwrite' => false,
                    'automatic_new_record' => false,
                    'manual_resolution_required' => true,
                    'conflict_count' => $preview['counts']['conflict'],
                    'item_ids' => $itemIds,
                    'items' => $stagedItems,
                ];
            } catch (Throwable $e) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }

        // Deterministic commit with up to 3x retry on MySQL 1213/1205 (Gap B)
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                return self::executeAtomicCommit($db, $preview, $operationId, $fileName, $fileSize, $fileSha, $actorUserId);
            } catch (\PDOException $e) {
                $code = (int) ($e->errorInfo[1] ?? 0);
                if (in_array($code, [1213, 1205], true) && $attempt < 3) {
                    usleep(50000 * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    /**
     * Transactional AUTH-03 Conflict Resolution with row-level FOR UPDATE + OCC + OPEN-CF-01 Governance Admin check.
     *
     * @param array<string,mixed> $sourceData
     * @return array<string,mixed>
     */
    public static function resolveConflict(
        PDO $db,
        int $batchId,
        int $itemId,
        string $resolution,
        int $actorUserId,
        ?int $expectedRowVersion = null,
        string $reason = '',
        array $sourceData = []
    ): array {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }

        $res = strtoupper(trim($resolution));
        if (!in_array($res, ['KEEP_EXISTING', 'ACCEPT_SOURCE_CHANGES', 'SKIP_ITEM', 'CANCEL_BATCH'], true)) {
            throw new CmValidationException("Invalid conflict resolution: {$resolution}");
        }
        $cleanReason = trim($reason);
        if ($res === 'ACCEPT_SOURCE_CHANGES' && $cleanReason === '') {
            throw new CmValidationException('resolution_reason is mandatory for ACCEPT_SOURCE_CHANGES.');
        }
        $cleanSource = self::sanitizeClientRow($sourceData);

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            // Row-level FOR UPDATE lock (Doc 03 §2, Doc 04 §2, CONF-04)
            $stmt = $db->prepare('SELECT * FROM cm_import_batch_items WHERE id = :id AND batch_id = :bid FOR UPDATE');
            $stmt->execute([':id' => $itemId, ':bid' => $batchId]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$item) {
                throw new CmValidationException("Conflict item #{$itemId} not found in batch #{$batchId}.");
            }

            // Idempotent if already resolved identically; 409 ALREADY_RESOLVED if resolved differently
            if ((string) $item['item_status'] !== 'AWAITING_RESOLUTION') {
                if ((string) ($item['conflict_resolution'] ?? '') === $res) {
                    if ($ownTx) {
                        $db->commit();
                    }
                    return [
                        'idempotent' => true,
                        'item_id' => $itemId,
                        'batch_id' => $batchId,
                        'conflict_resolution' => $res,
                        'item_status' => (string) $item['item_status'],
                    ];
                }
                throw new CmConflictException('ALREADY_RESOLVED: Conflict item was already resolved differently by another user.');
            }

            $entityType = (string) $item['entity_type'];
            $internalId = (int) ($item['internal_entity_id'] ?? 0);
            $storedExpectedRv = $item['expected_catalog_row_version'] !== null ? (int) $item['expected_catalog_row_version'] : null;
            $checkRv = $expectedRowVersion ?? $storedExpectedRv ?? 0;

            $bRowStmt = $db->prepare('SELECT operation_id, source_system FROM cm_import_batches WHERE id = :bid LIMIT 1');
            $bRowStmt->execute([':bid' => $batchId]);
            $bRow = $bRowStmt->fetch(PDO::FETCH_ASSOC) ?: ['operation_id' => CmAuditService::uuidV4(), 'source_system' => 'EXCEL_V2'];
            $opId = (string) $bRow['operation_id'];
            $srcSys = (string) $bRow['source_system'];

            if ($res === 'CANCEL_BATCH') {
                $db->prepare("UPDATE cm_import_batches SET status = 'CANCELLED', completed_at = NOW() WHERE id = :bid")
                    ->execute([':bid' => $batchId]);
                $db->prepare("UPDATE cm_import_batch_items SET item_status = 'SKIPPED', conflict_resolution = 'CANCEL_BATCH', resolved_by = :uid, resolved_at = NOW(), resolution_reason = :r WHERE batch_id = :bid AND item_status IN ('PENDING','AWAITING_RESOLUTION')")
                    ->execute([':uid' => $actorUserId, ':r' => $cleanReason ?: 'Batch cancelled', ':bid' => $batchId]);
                CmAuditService::record($db, 'IMPORT_BATCH', $batchId, 'CONFLICT_RESOLVED', $actorUserId, null, [
                    'resolution' => 'CANCEL_BATCH',
                    'reason' => $cleanReason,
                ], $opId);
                if ($ownTx) {
                    $db->commit();
                }
                return ['idempotent' => false, 'item_id' => $itemId, 'batch_id' => $batchId, 'conflict_resolution' => 'CANCEL_BATCH', 'batch_status' => 'CANCELLED'];
            }

            $newStatus = ($res === 'SKIP_ITEM') ? 'SKIPPED' : 'SUCCEEDED';
            if ($res === 'ACCEPT_SOURCE_CHANGES') {
                if ($internalId <= 0 || $checkRv <= 0) {
                    throw new CmValidationException('Valid internal_entity_id and expected_row_version are required for ACCEPT_SOURCE_CHANGES.');
                }
                if ($entityType === 'CONTROL_FAMILY') {
                    // OPEN-CF-01: Must be System Admin or Governance Admin (server-side check; standard CM Manager denied 403 + audited)
                    if (!self::isGovernanceAdmin($db, $actorUserId)) {
                        CmAuditService::record($db, 'CONTROL_FAMILY', $internalId, 'UNAUTHORIZED_CF_CONFLICT_RESOLUTION', $actorUserId, null, [
                            'batch_id' => $batchId,
                            'item_id' => $itemId,
                            'reason' => 'Governance Admin or System Admin role required for Control Family ACCEPT_SOURCE_CHANGES (OPEN-CF-01)',
                        ], $opId);
                        if ($ownTx) {
                            $db->commit();
                        }
                        throw new CmAuthorizationException('Governance Admin or System Admin role is required for Control Family ACCEPT_SOURCE_CHANGES (OPEN-CF-01).');
                    }
                    // Preserves ENUM('active','inactive','archived') — NO draft enum, OCC enforced inside updateFamily()
                    try {
                        CmControlFamilyService::updateFamily($db, $internalId, [
                            'family_name' => $cleanSource['family_name'] ?? null,
                            'description' => $cleanSource['description'] ?? null,
                        ], $actorUserId, $checkRv);
                    } catch (CmConflictException $ce) {
                        throw new CmConflictException('STALE_CATALOG_VERSION: ' . $ce->getMessage());
                    }
                } elseif ($entityType === 'SECURITY_CONTROL') {
                    try {
                        CmCatalogService::updateControlDraft($db, $internalId, $cleanSource, $actorUserId, $checkRv);
                    } catch (CmConflictException $ce) {
                        throw new CmConflictException('STALE_CATALOG_VERSION: ' . $ce->getMessage());
                    }
                } elseif ($entityType === 'CONTROL_MEASURE') {
                    $curStmt = $db->prepare('SELECT * FROM cm_measure_catalog WHERE id = :id FOR UPDATE');
                    $curStmt->execute([':id' => $internalId]);
                    $before = $curStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$before) {
                        throw new CmValidationException("Control Measure #{$internalId} not found.");
                    }
                    if ((int) $before['row_version'] !== $checkRv) {
                        throw new CmConflictException('STALE_CATALOG_VERSION: Control Measure was modified concurrently.');
                    }
                    $uStmt = $db->prepare(
                        "UPDATE cm_measure_catalog
                         SET measure_name = :name,
                             description = :desc,
                             measure_type = :mtype,
                             default_criticality = :crit,
                             implementation_requirement = :impl_req,
                             expected_outcome = :exp_out,
                             evidence_requirement = :ev_req,
                             lifecycle_status = 'draft',
                             approved_by = NULL,
                             approved_at = NULL,
                             created_by = :uid,
                             row_version = row_version + 1
                         WHERE id = :id AND row_version = :rv"
                    );
                    $uStmt->execute([
                        ':name' => $cleanSource['measure_name'] ?? $before['measure_name'],
                        ':desc' => $cleanSource['description'] ?? $before['description'],
                        ':mtype' => $cleanSource['measure_type'] ?? $before['measure_type'],
                        ':crit' => $cleanSource['default_criticality'] ?? $before['default_criticality'],
                        ':impl_req' => $cleanSource['implementation_requirement'] ?? $before['implementation_requirement'],
                        ':exp_out' => $cleanSource['expected_outcome'] ?? $before['expected_outcome'],
                        ':ev_req' => $cleanSource['evidence_requirement'] ?? $before['evidence_requirement'],
                        ':uid' => $actorUserId,
                        ':id' => $internalId,
                        ':rv' => $checkRv,
                    ]);
                    if ($uStmt->rowCount() === 0) {
                        throw new CmConflictException('STALE_CATALOG_VERSION: Concurrent modification on Control Measure.');
                    }
                    CmAuditService::record($db, 'MEASURE_CATALOG', $internalId, 'UPDATE_DRAFT', $actorUserId, [
                        'measure_name' => $before['measure_name'],
                        'lifecycle_status' => $before['lifecycle_status'],
                        'row_version' => (int) $before['row_version'],
                    ], [
                        'measure_name' => $cleanSource['measure_name'] ?? $before['measure_name'],
                        'lifecycle_status' => 'draft',
                        'row_version' => $checkRv + 1,
                        'resolution_reason' => $cleanReason,
                    ], $opId);
                    self::syncMeasureToFrameworkControls(
                        $db,
                        (string) ($before['measure_code'] ?? ''),
                        (string) ($cleanSource['measure_name'] ?? $before['measure_name'] ?? ''),
                        (string) ($cleanSource['description'] ?? $before['description'] ?? '')
                    );
                }

                // Update stored source_content_hash in cm_external_source_map
                $newHash = CmCanonicalJsonService::hashImportSource($entityType, $cleanSource);
                $db->prepare(
                    "UPDATE cm_external_source_map
                     SET source_content_hash = :h, updated_by = :uid, import_batch_id = :bid
                     WHERE source_system = :sys AND source_entity_type = :etype AND external_source_id = :ext AND mapping_status = 'ACTIVE'"
                )->execute([
                    ':h' => $newHash,
                    ':uid' => $actorUserId,
                    ':bid' => $batchId,
                    ':sys' => $srcSys,
                    ':etype' => $entityType,
                    ':ext' => (string) $item['external_source_id'],
                ]);
            }

            $db->prepare(
                'UPDATE cm_import_batch_items
                 SET item_status = :st, conflict_resolution = :res, resolved_by = :uid, resolved_at = NOW(), resolution_reason = :r
                 WHERE id = :id'
            )->execute([
                ':st' => $newStatus,
                ':res' => $res,
                ':uid' => $actorUserId,
                ':r' => $cleanReason !== '' ? $cleanReason : null,
                ':id' => $itemId,
            ]);

            CmAuditService::record($db, 'IMPORT_BATCH_ITEM', $itemId, 'CONFLICT_RESOLVED', $actorUserId, [
                'item_status' => 'AWAITING_RESOLUTION',
                'entity_type' => $entityType,
                'internal_entity_id' => $internalId,
            ], [
                'item_status' => $newStatus,
                'conflict_resolution' => $res,
                'resolution_reason' => $cleanReason,
            ], $opId);

            if ($ownTx) {
                $db->commit();
            }
            return [
                'idempotent' => false,
                'item_id' => $itemId,
                'batch_id' => $batchId,
                'conflict_resolution' => $res,
                'item_status' => $newStatus,
            ];
        } catch (Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Idempotently sync an imported Control Measure into legacy framework_controls
     * so it appears in Legacy Controls (Details) and Legacy Controls (Manage).
     */
    public static function syncMeasureToFrameworkControls(
        PDO $db,
        string $measureCode,
        string $measureName,
        ?string $description = null,
        int $ownerUserId = 0
    ): int {
        $code = substr(trim($measureCode), 0, 100);
        $name = substr(trim($measureName), 0, 1000);
        if ($code === '' || $name === '' || !self::tableExists($db, 'framework_controls')) {
            return 0;
        }
        $desc = trim((string) ($description ?? ''));
        $ownerId = $ownerUserId > 0 ? $ownerUserId : (int) ($_SESSION['uid'] ?? 9);
        if ($ownerId <= 0) {
            $ownerId = 9;
        }

        $sel = $db->prepare('SELECT id, short_name, description FROM framework_controls WHERE control_number = :code AND deleted = 0 LIMIT 1');
        $sel->execute([':code' => $code]);
        $existing = $sel->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $fcId = (int) $existing['id'];
            if ((string) ($existing['short_name'] ?? '') !== $name || (string) ($existing['description'] ?? '') !== $desc) {
                $upd = $db->prepare('UPDATE framework_controls SET short_name = :name, description = :desc WHERE id = :id');
                $upd->execute([':name' => $name, ':desc' => $desc, ':id' => $fcId]);
            }
            return $fcId;
        }

        $ins = $db->prepare(
            "INSERT INTO framework_controls
                (short_name, long_name, description, control_owner, control_class, control_phase,
                 control_number, control_maturity, ce_design_percent, de_l, de_i, desired_maturity,
                 control_priority, control_status, lifecycle_status, family,
                 status, deleted, definition_source, control_origin, migration_source, submission_date)
             VALUES
                (:name, '', :desc, :owner, 0, 0,
                 :code, 0, 1.0000, 100.00, 100.00, 0,
                 0, 1, 'active', 0,
                 1, 0, 'imported', 'cm_import_v2', 'cm_measure_catalog', NOW())"
        );
        $ins->execute([
            ':name' => $name,
            ':desc' => $desc,
            ':owner' => $ownerId,
            ':code' => $code,
        ]);
        $fcId = (int) $db->lastInsertId();
        if ($fcId > 0 && self::tableExists($db, 'framework_control_type_mappings')) {
            $db->prepare('INSERT IGNORE INTO framework_control_type_mappings (control_id, control_type_id) VALUES (:cid, 1)')
                ->execute([':cid' => $fcId]);
        }
        return $fcId;
    }

    /**
     * Server-side Governance Admin / System Admin check for OPEN-CF-01 Control Family conflict updates.
     */
    public static function isGovernanceAdmin(PDO $db, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        // Check legacy admin flag on user table (value = uid, admin = 1)
        $uStmt = $db->prepare('SELECT admin FROM user WHERE value = :uid LIMIT 1');
        $uStmt->execute([':uid' => $userId]);
        $isAdmin = (int) $uStmt->fetchColumn();
        if ($isAdmin === 1) {
            return true;
        }
        // Check unified RBAC role_scopes for GLOBAL admin/governance_admin role if table exists
        if (self::tableExists($db, 'rbac_user_roles') && self::tableExists($db, 'rbac_roles')) {
            $rStmt = $db->prepare(
                "SELECT COUNT(*) FROM rbac_user_roles ur
                 INNER JOIN rbac_roles r ON r.id = ur.role_id
                 WHERE ur.user_id = :uid AND LOWER(r.role_key) IN ('system_admin','governance_admin','super_admin')"
            );
            $rStmt->execute([':uid' => $userId]);
            if ((int) $rStmt->fetchColumn() > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Execute deterministic atomic commit (Gap B lock order).
     *
     * @param array<string,mixed> $preview
     * @return array<string,mixed>
     */
    private static function executeAtomicCommit(
        PDO $db,
        array $preview,
        string $operationId,
        ?string $fileName,
        ?int $fileSize,
        ?string $fileSha,
        int $actorUserId
    ): array {
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $sourceSystem = (string) $preview['source_system'];
            $importMode = (string) $preview['import_mode'];
            $batchId = self::insertBatch($db, $operationId, $importMode, $sourceSystem, $fileName, $fileSize, $fileSha, $preview['preview_token'], 'RUNNING', $preview['counts'], $actorUserId);

            $cfItems = [];
            $scItems = [];
            $cmItems = [];
            $legItems = [];
            foreach ($preview['items'] as $it) {
                if ($it['entity_type'] === 'CONTROL_FAMILY') {
                    $cfItems[] = $it;
                } elseif ($it['entity_type'] === 'SECURITY_CONTROL') {
                    $scItems[] = $it;
                } elseif ($it['sheet_name'] === 'LegacyBindings') {
                    $legItems[] = $it;
                } else {
                    $cmItems[] = $it;
                }
            }

            // Gap B Deterministic Sorting:
            // 1. Control Families by external_source_id ASC
            usort($cfItems, static fn(array $a, array $b): int => strcmp((string) $a['external_source_id'], (string) $b['external_source_id']));
            // 2. Security Controls by (primary_team_id ASC, external_source_id ASC)
            usort($scItems, static function (array $a, array $b): int {
                $ta = (int) ($a['incoming_data']['primary_team_id'] ?? 0);
                $tb = (int) ($b['incoming_data']['primary_team_id'] ?? 0);
                return $ta !== $tb ? ($ta <=> $tb) : strcmp((string) $a['external_source_id'], (string) $b['external_source_id']);
            });
            // 3. New Control Measures by external_source_id ASC
            usort($cmItems, static fn(array $a, array $b): int => strcmp((string) $a['external_source_id'], (string) $b['external_source_id']));
            // 4. Legacy Bindings by legacy_fc_id ASC
            usort($legItems, static fn(array $a, array $b): int => ((int) ($a['internal_entity_id'] ?? 0)) <=> ((int) ($b['internal_entity_id'] ?? 0)));

            $cfExtToId = [];
            $scExtToId = [];
            $cmExtToId = [];
            $createdCount = 0;
            $reusedCount = 0;
            $associatedCount = 0;
            $skippedCount = 0;
            $results = [];

            // Stage 1: Control Families
            foreach ($cfItems as $it) {
                $extId = (string) $it['external_source_id'];
                if ($it['operation_type'] === 'REUSE_EXISTING') {
                    $intId = (int) $it['internal_entity_id'];
                    $cfExtToId[$extId] = $intId;
                    $reusedCount++;
                    self::insertBatchItem($db, $batchId, $it, 'SUCCEEDED', null);
                    $results[] = ['entity_type' => 'CONTROL_FAMILY', 'external_source_id' => $extId, 'operation' => 'REUSE_EXISTING', 'id' => $intId];
                    continue;
                }
                $data = $it['incoming_data'];
                $newId = CmControlFamilyService::createFamily($db, [
                    'family_name' => $data['family_name'],
                    'description' => $data['description'] ?? null,
                ], $actorUserId);
                $code = (string) $db->query("SELECT family_code FROM cm_control_families WHERE id = {$newId}")->fetchColumn();
                self::insertExternalMap($db, $sourceSystem, 'CONTROL_FAMILY', $extId, $newId, (string) $it['source_content_hash'], $batchId, $actorUserId);
                $cfExtToId[$extId] = $newId;
                $createdCount++;
                $it['internal_entity_id'] = $newId;
                self::insertBatchItem($db, $batchId, $it, 'SUCCEEDED', $code);
                $results[] = ['entity_type' => 'CONTROL_FAMILY', 'external_source_id' => $extId, 'operation' => 'CREATE_NEW', 'id' => $newId, 'code' => $code];
            }

            // Stage 2: Security Controls (sorted by primary_team_id ASC to prevent AB-BA deadlocks!)
            $cfScPairs = [];
            foreach ($scItems as $it) {
                $extId = (string) $it['external_source_id'];
                $data = $it['incoming_data'] ?? [];
                if ($it['operation_type'] === 'REUSE_EXISTING') {
                    $intId = (int) $it['internal_entity_id'];
                    $scExtToId[$extId] = $intId;
                    $reusedCount++;
                    self::insertBatchItem($db, $batchId, $it, 'SUCCEEDED', null);
                    $results[] = ['entity_type' => 'SECURITY_CONTROL', 'external_source_id' => $extId, 'operation' => 'REUSE_EXISTING', 'id' => $intId];
                } else {
                    $newId = CmCatalogService::createControl($db, [
                        'control_id' => trim((string) ($data['control_id'] ?? '')),
                        'code_format' => trim((string) ($data['code_format'] ?? '')),
                        'title' => $data['title'],
                        'domain' => $data['domain'] ?? 'General',
                        'control_type' => $data['control_type'] ?? 'preventive',
                        'framework' => $data['framework'] ?? 'MBIT',
                        'control_objective' => $data['control_objective'] ?? null,
                        'description' => $data['description'] ?? null,
                        'control_entity_type' => 'SECURITY_CONTROL',
                        'primary_team_id' => (int) ($data['primary_team_id'] ?? 0),
                        'allow_pending_ownership' => !empty($data['allow_pending_ownership']),
                    ], $actorUserId);
                    $code = (string) $db->query("SELECT control_id FROM ce_control_library WHERE id = {$newId}")->fetchColumn();
                    self::insertExternalMap($db, $sourceSystem, 'SECURITY_CONTROL', $extId, $newId, (string) $it['source_content_hash'], $batchId, $actorUserId);
                    $scExtToId[$extId] = $newId;
                    $createdCount++;
                    $it['internal_entity_id'] = $newId;
                    self::insertBatchItem($db, $batchId, $it, 'SUCCEEDED', $code);
                    $results[] = ['entity_type' => 'SECURITY_CONTROL', 'external_source_id' => $extId, 'operation' => 'CREATE_NEW', 'id' => $newId, 'code' => $code];
                }
                // Queue CF <-> SC association if parent_family_ext_id(s) provided
                $pFamExts = [];
                if (!empty($data['parent_family_ext_ids']) && is_array($data['parent_family_ext_ids'])) {
                    foreach ($data['parent_family_ext_ids'] as $fe) {
                        $feStr = trim((string) $fe);
                        if ($feStr !== '') {
                            $pFamExts[$feStr] = true;
                        }
                    }
                }
                $pFamExt = trim((string) ($data['parent_family_ext_id'] ?? ''));
                if ($pFamExt !== '') {
                    $pFamExts[$pFamExt] = true;
                }
                foreach (array_keys($pFamExts) as $feStr) {
                    if (isset($cfExtToId[$feStr])) {
                        $cfScPairs[] = ['family_id' => $cfExtToId[$feStr], 'sc_id' => $scExtToId[$extId]];
                    }
                }
            }

            // Stage 3: New Control Measures
            $scCmPairs = [];
            foreach ($cmItems as $it) {
                $extId = (string) $it['external_source_id'];
                $data = $it['incoming_data'] ?? [];
                if ($it['operation_type'] === 'REUSE_EXISTING') {
                    $intId = (int) $it['internal_entity_id'];
                    $cmExtToId[$extId] = $intId;
                    $reusedCount++;
                    $mcRow = $db->query("SELECT measure_code, measure_name, description FROM cm_measure_catalog WHERE id = {$intId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                    if ($mcRow) {
                        self::syncMeasureToFrameworkControls(
                            $db,
                            (string) ($mcRow['measure_code'] ?? ''),
                            (string) ($mcRow['measure_name'] ?? ''),
                            $mcRow['description'] !== null ? (string) $mcRow['description'] : null
                        );
                    }
                    self::insertBatchItem($db, $batchId, $it, 'SUCCEEDED', null);
                    $results[] = ['entity_type' => 'CONTROL_MEASURE', 'external_source_id' => $extId, 'operation' => 'REUSE_EXISTING', 'id' => $intId];
                } else {
                    $newId = CmCatalogService::createMeasure($db, [
                        'measure_name' => $data['measure_name'],
                        'description' => $data['description'] ?? null,
                        'measure_type' => $data['measure_type'] ?? 'preventive',
                        'default_criticality' => $data['default_criticality'] ?? 'normal',
                        'implementation_requirement' => $data['implementation_requirement'] ?? null,
                        'expected_outcome' => $data['expected_outcome'] ?? null,
                        'evidence_requirement' => $data['evidence_requirement'] ?? null,
                    ], $actorUserId);
                    $code = (string) $db->query("SELECT measure_code FROM cm_measure_catalog WHERE id = {$newId}")->fetchColumn();
                    self::syncMeasureToFrameworkControls(
                        $db,
                        $code,
                        (string) ($data['measure_name'] ?? ''),
                        isset($data['description']) ? (string) $data['description'] : null
                    );
                    self::insertExternalMap($db, $sourceSystem, 'CONTROL_MEASURE', $extId, $newId, (string) $it['source_content_hash'], $batchId, $actorUserId);
                    $cmExtToId[$extId] = $newId;
                    $createdCount++;
                    $it['internal_entity_id'] = $newId;
                    self::insertBatchItem($db, $batchId, $it, 'SUCCEEDED', $code);
                    $results[] = ['entity_type' => 'CONTROL_MEASURE', 'external_source_id' => $extId, 'operation' => 'CREATE_NEW', 'id' => $newId, 'code' => $code];
                }
                $pScExt = trim((string) ($data['parent_sc_ext_id'] ?? ''));
                if ($pScExt !== '' && isset($scExtToId[$pScExt])) {
                    $scCmPairs[] = ['sc_id' => $scExtToId[$pScExt], 'cm_id' => $cmExtToId[$extId]];
                }
            }

            // Stage 4: Real Legacy Measure Persistence via CmCatalogService::importMeasuresToControl() (AUD-02)
            foreach ($legItems as $it) {
                if ($it['operation_type'] === 'SKIP') {
                    $skippedCount++;
                    self::insertBatchItem($db, $batchId, $it, 'SKIPPED', null);
                } else {
                    $fcId = (int) ($it['incoming_data']['legacy_framework_control_id'] ?? $it['internal_entity_id'] ?? 0);
                    $scId = (int) ($it['incoming_data']['security_control_id'] ?? 0);
                    if ($fcId <= 0 || $scId <= 0) {
                        throw new CmValidationException('Valid legacy_framework_control_id and security_control_id are required for Legacy Measure binding.');
                    }
                    $bindRes = CmCatalogService::importMeasuresToControl($db, $scId, [], $actorUserId, [
                        'legacy_framework_control_ids' => [$fcId],
                    ]);
                    $boundCount = count($bindRes['added'] ?? []) + count($bindRes['reimported'] ?? []);
                    $skippedDup = count($bindRes['already_present'] ?? []);
                    if ($boundCount > 0) {
                        $associatedCount += $boundCount;
                        self::insertBatchItem($db, $batchId, $it, 'SUCCEEDED', "LEG-MSR-{$fcId}");
                    } else {
                        $skippedCount += max(1, $skippedDup);
                        self::insertBatchItem($db, $batchId, $it, 'SKIPPED', "LEG-MSR-{$fcId}");
                    }
                }
            }

            // Stage 5: Deterministic M:N Associations (sorted parent_id ASC, child_id ASC)
            usort($cfScPairs, static fn(array $a, array $b): int => ($a['family_id'] <=> $b['family_id']) ?: ($a['sc_id'] <=> $b['sc_id']));
            foreach ($cfScPairs as $p) {
                $chk = $db->prepare("SELECT COUNT(*) FROM cm_control_family_map WHERE family_id = :f AND enterprise_control_id = :s AND membership_status = 'ACTIVE'");
                $chk->execute([':f' => $p['family_id'], ':s' => $p['sc_id']]);
                if ((int) $chk->fetchColumn() === 0) {
                    CmControlFamilyService::importControlsToFamily($db, $p['family_id'], [$p['sc_id']], $actorUserId);
                    $associatedCount++;
                }
            }

            usort($scCmPairs, static fn(array $a, array $b): int => ($a['sc_id'] <=> $b['sc_id']) ?: ($a['cm_id'] <=> $b['cm_id']));
            foreach ($scCmPairs as $p) {
                $chk = $db->prepare("SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = :s AND measure_id = :m AND membership_status = 'ACTIVE'");
                $chk->execute([':s' => $p['sc_id'], ':m' => $p['cm_id']]);
                if ((int) $chk->fetchColumn() === 0) {
                    CmCatalogService::mapMeasureToControl($db, [
                        'library_control_id' => $p['sc_id'],
                        'measure_id' => $p['cm_id'],
                    ], $actorUserId);
                    $associatedCount++;
                }
            }

            $db->prepare(
                "UPDATE cm_import_batches
                 SET status = 'COMPLETED', created_count = :c, reused_count = :r, associated_count = :a, skipped_count = :s, completed_at = NOW()
                 WHERE id = :bid"
            )->execute([
                ':c' => $createdCount,
                ':r' => $reusedCount,
                ':a' => $associatedCount,
                ':s' => $skippedCount,
                ':bid' => $batchId,
            ]);

            CmAuditService::record($db, 'IMPORT_BATCH', $batchId, 'IMPORT_COMMITTED', $actorUserId, null, [
                'operation_id' => $operationId,
                'import_mode' => $importMode,
                'created_count' => $createdCount,
                'reused_count' => $reusedCount,
                'associated_count' => $associatedCount,
                'skipped_count' => $skippedCount,
            ], $operationId);

            if ($ownTx) {
                $db->commit();
            }

            return [
                'batch_id' => $batchId,
                'operation_id' => $operationId,
                'status' => 'COMPLETED',
                'created_count' => $createdCount,
                'reused_count' => $reusedCount,
                'associated_count' => $associatedCount,
                'skipped_count' => $skippedCount,
                'results' => $results,
            ];
        } catch (Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Finalize an existing staged batch IN PLACE without creating a second batch row (AUD-06).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private static function finalizeStagedBatch(PDO $db, array $payload, int $actorUserId, int $existingBatchId): array
    {
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $bStmt = $db->prepare('SELECT *, TIMESTAMPDIFF(SECOND, started_at, NOW()) AS age_seconds FROM cm_import_batches WHERE id = :id FOR UPDATE');
            $bStmt->execute([':id' => $existingBatchId]);
            $batch = $bStmt->fetch(PDO::FETCH_ASSOC);
            if (!$batch) {
                throw new CmValidationException("Import batch #{$existingBatchId} not found.");
            }
            $bStatus = (string) $batch['status'];
            if ($bStatus === 'COMPLETED') {
                if ($ownTx) {
                    $db->commit();
                }
                return [
                    'batch_id' => $existingBatchId,
                    'operation_id' => (string) $batch['operation_id'],
                    'status' => 'COMPLETED',
                    'idempotent' => true,
                    'created_count' => (int) $batch['created_count'],
                    'reused_count' => (int) $batch['reused_count'],
                    'associated_count' => (int) $batch['associated_count'],
                    'skipped_count' => (int) $batch['skipped_count'],
                    'results' => [],
                ];
            }
            if (!in_array($bStatus, ['AWAITING_CONFLICT_RESOLUTION', 'PREVIEWED'], true)) {
                throw new CmValidationException("Import batch #{$existingBatchId} cannot be finalized from status '{$bStatus}'.");
            }

            // OBS-01: Mandatory non-empty 64-hex-char preview_token bound to this exact staged batch
            $suppliedTok = trim((string) ($payload['preview_token'] ?? ''));
            if ($suppliedTok === '' || !preg_match('/^[a-f0-9]{64}$/i', $suppliedTok)) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                self::auditPreviewTokenRejection($db, $existingBatchId, $actorUserId, 'PREVIEW_TOKEN_REQUIRED');
                throw new CmValidationException('PREVIEW_TOKEN_REQUIRED: Mandatory preview_token missing for staged batch finalization.');
            }
            $persistedTok = strtolower(trim((string) ($batch['preview_token'] ?? '')));
            if ($persistedTok === '' || !hash_equals($persistedTok, strtolower($suppliedTok))) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                self::auditPreviewTokenRejection($db, $existingBatchId, $actorUserId, 'STALE_OR_CROSS_BATCH_TOKEN');
                throw new CmValidationException('STALE_PREVIEW_TOKEN: Submitted preview_token does not match staged batch.');
            }

            // OBS-01 / AUD-R1-01: Unified 1800s TTL boundary using authoritative DB clock (1799s=VALID, 1800s=EXPIRED)
            $ageSeconds = isset($batch['age_seconds']) ? (int) $batch['age_seconds'] : 0;
            if ($ageSeconds >= self::PREVIEW_TOKEN_TTL_SECONDS) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                self::auditPreviewTokenRejection($db, $existingBatchId, $actorUserId, 'PREVIEW_TOKEN_EXPIRED');
                throw new CmValidationException('PREVIEW_TOKEN_EXPIRED: Staged batch preview token has expired.');
            }

            // OBS-01: Prevent cross-batch token reuse
            $otherStmt = $db->prepare("SELECT id FROM cm_import_batches WHERE preview_token = :tok AND id <> :bid AND status = 'COMPLETED' LIMIT 1");
            $otherStmt->execute([':tok' => $persistedTok, ':bid' => $existingBatchId]);
            if ($otherStmt->fetchColumn() !== false) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                self::auditPreviewTokenRejection($db, $existingBatchId, $actorUserId, 'CROSS_BATCH_TOKEN_REUSE');
                throw new CmValidationException('PREVIEW_TOKEN_REPLAY: Preview token already consumed by another batch.');
            }

            $iStmt = $db->prepare('SELECT * FROM cm_import_batch_items WHERE batch_id = :bid ORDER BY id ASC FOR UPDATE');
            $iStmt->execute([':bid' => $existingBatchId]);
            $batchItems = $iStmt->fetchAll(PDO::FETCH_ASSOC);

            $resolvedDispositions = [];
            $stagedKeyMultiset = [];
            foreach ($batchItems as $bi) {
                if ((string) $bi['item_status'] === 'AWAITING_RESOLUTION') {
                    throw new CmConflictException('Cannot commit batch while unresolved AUTH-03 conflicts remain.');
                }
                $key = (string) $bi['entity_type'] . ':' . (string) $bi['external_source_id'];
                $stagedKeyMultiset[] = $key;
                if ($bi['conflict_resolution'] !== null) {
                    $resolvedDispositions[$key] = (string) $bi['conflict_resolution'];
                }
            }
            sort($stagedKeyMultiset);

            // OBS-01: Optional disposition-drift guard if caller supplies expected_dispositions map
            if (isset($payload['expected_dispositions']) && is_array($payload['expected_dispositions'])) {
                foreach ($payload['expected_dispositions'] as $dKey => $dVal) {
                    if (($resolvedDispositions[(string) $dKey] ?? null) !== strtoupper(trim((string) $dVal))) {
                        if ($ownTx && $db->inTransaction()) {
                            $db->rollBack();
                        }
                        self::auditPreviewTokenRejection($db, $existingBatchId, $actorUserId, 'DISPOSITION_DRIFT');
                        throw new CmValidationException("DISPOSITION_DRIFT: Conflict disposition changed for {$dKey}.");
                    }
                }
            }

            $preview = self::preview($db, $payload, $actorUserId);
            if ($preview['has_errors']) {
                throw new CmValidationException('Import validation failed; fix all ERROR rows before finalizing batch.');
            }

            // R2.2: Strict item-set parity check (reject missing, extra, duplicated, or altered item sets)
            $submittedKeyMultiset = [];
            foreach ($preview['items'] as $it) {
                $key = (string) $it['entity_type'] . ':' . (string) $it['external_source_id'];
                $submittedKeyMultiset[] = $key;
                if ($it['operation_type'] === 'CONFLICT' && !isset($resolvedDispositions[$key])) {
                    throw new CmConflictException("UNRESOLVED_CONFLICT: Submitted payload contains unresolved conflict for {$key}.");
                }
            }
            sort($submittedKeyMultiset);
            if ($stagedKeyMultiset !== $submittedKeyMultiset) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                self::auditPreviewTokenRejection($db, $existingBatchId, $actorUserId, 'PAYLOAD_ITEM_SET_MISMATCH');
                throw new CmValidationException('PAYLOAD_ITEM_SET_MISMATCH: Submitted items do not match staged batch items.');
            }

            // OBS-01: Reconstruct staging-time preview_token to detect ANY content or parent-link drift on CREATE_NEW/CONFLICT rows
            $reconCounts = $preview['counts'];
            $reconItems = $preview['items'];
            foreach ($reconItems as &$ri) {
                $rKey = (string) $ri['entity_type'] . ':' . (string) $ri['external_source_id'];
                if (($resolvedDispositions[$rKey] ?? null) === 'ACCEPT_SOURCE_CHANGES' && $ri['operation_type'] === 'REUSE_EXISTING') {
                    $ri['operation_type'] = 'CONFLICT';
                    $reconCounts['reuse_existing'] = max(0, (int) ($reconCounts['reuse_existing'] ?? 0) - 1);
                    $reconCounts['conflict'] = (int) ($reconCounts['conflict'] ?? 0) + 1;
                }
            }
            unset($ri);
            $reconstructedTok = self::computePreviewToken($preview['import_mode'], $preview['source_system'], $reconCounts, $reconItems);
            if (!hash_equals($persistedTok, $reconstructedTok)) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                self::auditPreviewTokenRejection($db, $existingBatchId, $actorUserId, 'STAGED_CONTENT_DRIFT');
                throw new CmValidationException('STAGED_CONTENT_DRIFT: Staged source content or dispositions changed after preview.');
            }

            $sourceSystem = (string) $batch['source_system'];
            $operationId = (string) $batch['operation_id'];
            $createdCount = 0;
            $reusedCount = 0;
            $associatedCount = 0;
            $skippedCount = 0;
            $results = [];

            $updItemStmt = $db->prepare(
                'UPDATE cm_import_batch_items
                 SET item_status = :st, internal_entity_id = :iid, assigned_business_code = :code
                 WHERE batch_id = :bid AND entity_type = :et AND external_source_id = :ext'
            );

            $cfItems = array_values(array_filter($preview['items'], static fn(array $i): bool => $i['entity_type'] === 'CONTROL_FAMILY'));
            $scItems = array_values(array_filter($preview['items'], static fn(array $i): bool => $i['entity_type'] === 'SECURITY_CONTROL'));
            $cmItems = array_values(array_filter($preview['items'], static fn(array $i): bool => $i['entity_type'] === 'CONTROL_MEASURE' && $i['sheet_name'] !== 'LegacyBindings'));
            $legItems = array_values(array_filter($preview['items'], static fn(array $i): bool => $i['sheet_name'] === 'LegacyBindings'));

            $cfExtToId = [];
            $scExtToId = [];
            $cmExtToId = [];
            $cfScPairs = [];
            $scCmPairs = [];

            // Stage 1: Control Families
            foreach ($cfItems as $it) {
                $extId = (string) $it['external_source_id'];
                $key = "CONTROL_FAMILY:{$extId}";
                $disp = $resolvedDispositions[$key] ?? null;
                if ($disp === 'SKIP_ITEM') {
                    $skippedCount++;
                    $results[] = ['entity_type' => 'CONTROL_FAMILY', 'external_source_id' => $extId, 'operation' => 'SKIP_ITEM'];
                    continue;
                }
                if ($disp === 'KEEP_EXISTING' || $disp === 'ACCEPT_SOURCE_CHANGES' || $it['operation_type'] === 'REUSE_EXISTING') {
                    $intId = (int) $it['internal_entity_id'];
                    $cfExtToId[$extId] = $intId;
                    $reusedCount++;
                    if ($disp === null) {
                        $updItemStmt->execute([':st' => 'SUCCEEDED', ':iid' => $intId, ':code' => null, ':bid' => $existingBatchId, ':et' => 'CONTROL_FAMILY', ':ext' => $extId]);
                    }
                    $results[] = ['entity_type' => 'CONTROL_FAMILY', 'external_source_id' => $extId, 'operation' => $disp ?? 'REUSE_EXISTING', 'id' => $intId];
                } elseif ($it['operation_type'] === 'CREATE_NEW') {
                    $data = $it['incoming_data'] ?? [];
                    $newId = CmControlFamilyService::createFamily($db, ['family_name' => $data['family_name'], 'description' => $data['description'] ?? null], $actorUserId);
                    $code = (string) $db->query("SELECT family_code FROM cm_control_families WHERE id = {$newId}")->fetchColumn();
                    self::insertExternalMap($db, $sourceSystem, 'CONTROL_FAMILY', $extId, $newId, (string) $it['source_content_hash'], $existingBatchId, $actorUserId);
                    $cfExtToId[$extId] = $newId;
                    $updItemStmt->execute([':st' => 'SUCCEEDED', ':iid' => $newId, ':code' => $code, ':bid' => $existingBatchId, ':et' => 'CONTROL_FAMILY', ':ext' => $extId]);
                    $createdCount++;
                    $results[] = ['entity_type' => 'CONTROL_FAMILY', 'external_source_id' => $extId, 'operation' => 'CREATE_NEW', 'id' => $newId, 'code' => $code];
                }
            }

            // Stage 2: Security Controls (deterministic lock ordering by team_prefix ASC)
            usort($scItems, static fn(array $a, array $b): int => strcmp((string) ($a['incoming_data']['team_prefix'] ?? ''), (string) ($b['incoming_data']['team_prefix'] ?? '')));
            foreach ($scItems as $it) {
                $extId = (string) $it['external_source_id'];
                $data = $it['incoming_data'] ?? [];
                $key = "SECURITY_CONTROL:{$extId}";
                $disp = $resolvedDispositions[$key] ?? null;
                if ($disp === 'SKIP_ITEM') {
                    $skippedCount++;
                    $results[] = ['entity_type' => 'SECURITY_CONTROL', 'external_source_id' => $extId, 'operation' => 'SKIP_ITEM'];
                    continue;
                }
                if ($disp === 'KEEP_EXISTING' || $disp === 'ACCEPT_SOURCE_CHANGES' || $it['operation_type'] === 'REUSE_EXISTING') {
                    $intId = (int) $it['internal_entity_id'];
                    $scExtToId[$extId] = $intId;
                    $reusedCount++;
                    if ($disp === null) {
                        $updItemStmt->execute([':st' => 'SUCCEEDED', ':iid' => $intId, ':code' => null, ':bid' => $existingBatchId, ':et' => 'SECURITY_CONTROL', ':ext' => $extId]);
                    }
                    $results[] = ['entity_type' => 'SECURITY_CONTROL', 'external_source_id' => $extId, 'operation' => $disp ?? 'REUSE_EXISTING', 'id' => $intId];
                } elseif ($it['operation_type'] === 'CREATE_NEW') {
                    $newId = CmCatalogService::createControl($db, [
                        'control_id' => trim((string) ($data['control_id'] ?? '')),
                        'code_format' => trim((string) ($data['code_format'] ?? '')),
                        'title' => $data['title'],
                        'domain' => $data['domain'] ?? 'General',
                        'control_type' => $data['control_type'] ?? 'preventive',
                        'framework' => $data['framework'] ?? 'MBIT',
                        'control_objective' => $data['control_objective'] ?? null,
                        'description' => $data['description'] ?? null,
                        'control_entity_type' => 'SECURITY_CONTROL',
                        'primary_team_id' => (int) ($data['primary_team_id'] ?? 0),
                        'allow_pending_ownership' => !empty($data['allow_pending_ownership']),
                    ], $actorUserId);
                    $code = (string) $db->query("SELECT control_id FROM ce_control_library WHERE id = {$newId}")->fetchColumn();
                    self::insertExternalMap($db, $sourceSystem, 'SECURITY_CONTROL', $extId, $newId, (string) $it['source_content_hash'], $existingBatchId, $actorUserId);
                    $scExtToId[$extId] = $newId;
                    $updItemStmt->execute([':st' => 'SUCCEEDED', ':iid' => $newId, ':code' => $code, ':bid' => $existingBatchId, ':et' => 'SECURITY_CONTROL', ':ext' => $extId]);
                    $createdCount++;
                    $results[] = ['entity_type' => 'SECURITY_CONTROL', 'external_source_id' => $extId, 'operation' => 'CREATE_NEW', 'id' => $newId, 'code' => $code];
                }
                $pFamExts = [];
                if (!empty($data['parent_family_ext_ids']) && is_array($data['parent_family_ext_ids'])) {
                    foreach ($data['parent_family_ext_ids'] as $fe) {
                        $feStr = trim((string) $fe);
                        if ($feStr !== '') {
                            $pFamExts[$feStr] = true;
                        }
                    }
                }
                $pFamExt = trim((string) ($data['parent_family_ext_id'] ?? ''));
                if ($pFamExt !== '') {
                    $pFamExts[$pFamExt] = true;
                }
                foreach (array_keys($pFamExts) as $feStr) {
                    if (isset($cfExtToId[$feStr]) && isset($scExtToId[$extId])) {
                        $cfScPairs[] = ['family_id' => $cfExtToId[$feStr], 'sc_id' => $scExtToId[$extId]];
                    }
                }
            }

            // Stage 3: New Control Measures
            foreach ($cmItems as $it) {
                $extId = (string) $it['external_source_id'];
                $data = $it['incoming_data'] ?? [];
                $key = "CONTROL_MEASURE:{$extId}";
                $disp = $resolvedDispositions[$key] ?? null;
                if ($disp === 'SKIP_ITEM') {
                    $skippedCount++;
                    $results[] = ['entity_type' => 'CONTROL_MEASURE', 'external_source_id' => $extId, 'operation' => 'SKIP_ITEM'];
                    continue;
                }
                if ($disp === 'KEEP_EXISTING' || $disp === 'ACCEPT_SOURCE_CHANGES' || $it['operation_type'] === 'REUSE_EXISTING') {
                    $intId = (int) $it['internal_entity_id'];
                    $cmExtToId[$extId] = $intId;
                    $reusedCount++;
                    $mcRow = $db->query("SELECT measure_code, measure_name, description FROM cm_measure_catalog WHERE id = {$intId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                    if ($mcRow) {
                        self::syncMeasureToFrameworkControls(
                            $db,
                            (string) ($mcRow['measure_code'] ?? ''),
                            (string) ($mcRow['measure_name'] ?? ''),
                            $mcRow['description'] !== null ? (string) $mcRow['description'] : null
                        );
                    }
                    if ($disp === null) {
                        $updItemStmt->execute([':st' => 'SUCCEEDED', ':iid' => $intId, ':code' => null, ':bid' => $existingBatchId, ':et' => 'CONTROL_MEASURE', ':ext' => $extId]);
                    }
                    $results[] = ['entity_type' => 'CONTROL_MEASURE', 'external_source_id' => $extId, 'operation' => $disp ?? 'REUSE_EXISTING', 'id' => $intId];
                } elseif ($it['operation_type'] === 'CREATE_NEW') {
                    $newId = CmCatalogService::createMeasure($db, [
                        'measure_name' => $data['measure_name'],
                        'description' => $data['description'] ?? null,
                        'measure_type' => $data['measure_type'] ?? 'preventive',
                        'default_criticality' => $data['default_criticality'] ?? 'normal',
                        'implementation_requirement' => $data['implementation_requirement'] ?? null,
                        'expected_outcome' => $data['expected_outcome'] ?? null,
                        'evidence_requirement' => $data['evidence_requirement'] ?? null,
                    ], $actorUserId);
                    $code = (string) $db->query("SELECT measure_code FROM cm_measure_catalog WHERE id = {$newId}")->fetchColumn();
                    self::syncMeasureToFrameworkControls(
                        $db,
                        $code,
                        (string) ($data['measure_name'] ?? ''),
                        isset($data['description']) ? (string) $data['description'] : null
                    );
                    self::insertExternalMap($db, $sourceSystem, 'CONTROL_MEASURE', $extId, $newId, (string) $it['source_content_hash'], $existingBatchId, $actorUserId);
                    $cmExtToId[$extId] = $newId;
                    $updItemStmt->execute([':st' => 'SUCCEEDED', ':iid' => $newId, ':code' => $code, ':bid' => $existingBatchId, ':et' => 'CONTROL_MEASURE', ':ext' => $extId]);
                    $createdCount++;
                    $results[] = ['entity_type' => 'CONTROL_MEASURE', 'external_source_id' => $extId, 'operation' => 'CREATE_NEW', 'id' => $newId, 'code' => $code];
                }
                $pScExt = trim((string) ($data['parent_sc_ext_id'] ?? ''));
                if ($pScExt !== '' && isset($scExtToId[$pScExt]) && isset($cmExtToId[$extId])) {
                    $scCmPairs[] = ['sc_id' => $scExtToId[$pScExt], 'cm_id' => $cmExtToId[$extId]];
                }
            }

            // Stage 4: Real Legacy Measure Persistence via CmCatalogService::importMeasuresToControl() (R2.1)
            foreach ($legItems as $it) {
                $extId = (string) $it['external_source_id'];
                $key = "CONTROL_MEASURE:{$extId}";
                $disp = $resolvedDispositions[$key] ?? null;
                if ($disp === 'SKIP_ITEM' || $it['operation_type'] === 'SKIP') {
                    $skippedCount++;
                    $updItemStmt->execute([':st' => 'SKIPPED', ':iid' => $it['internal_entity_id'], ':code' => null, ':bid' => $existingBatchId, ':et' => 'CONTROL_MEASURE', ':ext' => $extId]);
                    continue;
                }
                $fcId = (int) ($it['incoming_data']['legacy_framework_control_id'] ?? $it['internal_entity_id'] ?? 0);
                $scId = (int) ($it['incoming_data']['security_control_id'] ?? 0);
                if ($scId <= 0 && !empty($it['incoming_data']['parent_sc_ext_id'])) {
                    $scId = (int) ($scExtToId[trim((string) $it['incoming_data']['parent_sc_ext_id'])] ?? 0);
                }
                if ($fcId <= 0 || $scId <= 0) {
                    throw new CmValidationException('Valid legacy_framework_control_id and security_control_id are required for Legacy Measure binding.');
                }
                $bindRes = CmCatalogService::importMeasuresToControl($db, $scId, [], $actorUserId, [
                    'legacy_framework_control_ids' => [$fcId],
                ]);
                $boundCount = count($bindRes['added'] ?? []) + count($bindRes['reimported'] ?? []);
                $skippedDup = count($bindRes['already_present'] ?? []);
                if ($boundCount > 0) {
                    $associatedCount += $boundCount;
                    $updItemStmt->execute([':st' => 'SUCCEEDED', ':iid' => $fcId, ':code' => "LEG-MSR-{$fcId}", ':bid' => $existingBatchId, ':et' => 'CONTROL_MEASURE', ':ext' => $extId]);
                } else {
                    $skippedCount += max(1, $skippedDup);
                    $updItemStmt->execute([':st' => 'SKIPPED', ':iid' => $fcId, ':code' => "LEG-MSR-{$fcId}", ':bid' => $existingBatchId, ':et' => 'CONTROL_MEASURE', ':ext' => $extId]);
                }
            }

            // Stage 5: Deterministic M:N Hierarchy Associations (sorted parent_id ASC, child_id ASC) (R2.1)
            usort($cfScPairs, static fn(array $a, array $b): int => ($a['family_id'] <=> $b['family_id']) ?: ($a['sc_id'] <=> $b['sc_id']));
            foreach ($cfScPairs as $p) {
                $chk = $db->prepare("SELECT COUNT(*) FROM cm_control_family_map WHERE family_id = :f AND enterprise_control_id = :s AND membership_status = 'ACTIVE'");
                $chk->execute([':f' => $p['family_id'], ':s' => $p['sc_id']]);
                if ((int) $chk->fetchColumn() === 0) {
                    CmControlFamilyService::importControlsToFamily($db, $p['family_id'], [$p['sc_id']], $actorUserId);
                    $associatedCount++;
                }
            }

            usort($scCmPairs, static fn(array $a, array $b): int => ($a['sc_id'] <=> $b['sc_id']) ?: ($a['cm_id'] <=> $b['cm_id']));
            foreach ($scCmPairs as $p) {
                $chk = $db->prepare("SELECT COUNT(*) FROM cm_control_measure_map WHERE library_control_id = :s AND measure_id = :m AND membership_status = 'ACTIVE'");
                $chk->execute([':s' => $p['sc_id'], ':m' => $p['cm_id']]);
                if ((int) $chk->fetchColumn() === 0) {
                    CmCatalogService::mapMeasureToControl($db, [
                        'library_control_id' => $p['sc_id'],
                        'measure_id' => $p['cm_id'],
                    ], $actorUserId);
                    $associatedCount++;
                }
            }

            $db->prepare(
                "UPDATE cm_import_batches
                 SET status = 'COMPLETED', created_count = :c, reused_count = :r, associated_count = :a, skipped_count = :s, completed_at = NOW()
                 WHERE id = :bid"
            )->execute([
                ':c' => $createdCount,
                ':r' => $reusedCount,
                ':a' => $associatedCount,
                ':s' => $skippedCount,
                ':bid' => $existingBatchId,
            ]);

            CmAuditService::record($db, 'IMPORT_BATCH', $existingBatchId, 'IMPORT_COMMITTED', $actorUserId, null, [
                'operation_id' => $operationId,
                'finalized_in_place' => true,
                'created_count' => $createdCount,
                'reused_count' => $reusedCount,
                'associated_count' => $associatedCount,
                'skipped_count' => $skippedCount,
            ], $operationId);

            if ($ownTx) {
                $db->commit();
            }

            return [
                'batch_id' => $existingBatchId,
                'operation_id' => $operationId,
                'status' => 'COMPLETED',
                'idempotent' => false,
                'finalized_in_place' => true,
                'created_count' => $createdCount,
                'reused_count' => $reusedCount,
                'associated_count' => $associatedCount,
                'skipped_count' => $skippedCount,
                'results' => $results,
            ];
        } catch (Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function buildItem(
        string $sheet,
        int $rowNumber,
        string $entityType,
        string $extId,
        string $opType,
        ?int $internalId,
        ?int $expectedRv,
        ?string $hash,
        ?string $errCode = null,
        ?string $errMsg = null,
        ?array $existingData = null,
        ?array $incomingData = null
    ): array {
        return [
            'sheet_name' => $sheet,
            'row_number' => $rowNumber,
            'entity_type' => $entityType,
            'external_source_id' => $extId,
            'operation_type' => $opType,
            'internal_entity_id' => $internalId,
            'expected_catalog_row_version' => $expectedRv,
            'source_content_hash' => $hash,
            'error_code' => $errCode,
            'error_message' => $errMsg,
            'existing_data' => $existingData,
            'incoming_data' => $incomingData,
        ];
    }

    private static function insertBatch(
        PDO $db,
        string $opId,
        string $mode,
        string $sourceSystem,
        ?string $fileName,
        ?int $fileSize,
        ?string $fileSha,
        string $previewToken,
        string $status,
        array $counts,
        int $actorUserId
    ): int {
        $stmt = $db->prepare(
            'INSERT INTO cm_import_batches
                (operation_id, import_mode, source_system, file_name, file_size_bytes, file_sha256, preview_token, status, total_items, conflict_count, initiated_by)
             VALUES
                (:op, :mode, :sys, :fn, :fs, :fsha, :pt, :st, :tot, :conf, :uid)'
        );
        $stmt->execute([
            ':op' => $opId,
            ':mode' => $mode,
            ':sys' => $sourceSystem,
            ':fn' => $fileName,
            ':fs' => $fileSize,
            ':fsha' => $fileSha,
            ':pt' => $previewToken,
            ':st' => $status,
            ':tot' => (int) ($counts['total_items'] ?? 0),
            ':conf' => (int) ($counts['conflict'] ?? 0),
            ':uid' => $actorUserId,
        ]);
        return (int) $db->lastInsertId();
    }

    private static function insertBatchItem(PDO $db, int $batchId, array $it, string $itemStatus, ?string $assignedCode): int
    {
        $stmt = $db->prepare(
            'INSERT INTO cm_import_batch_items
                (batch_id, sheet_name, `row_number`, entity_type, external_source_id, operation_type, item_status,
                 internal_entity_id, expected_catalog_row_version, assigned_business_code, error_code, error_message)
             VALUES
                (:bid, :sh, :rn, :et, :ext, :op, :st, :iid, :rv, :code, :ec, :em)'
        );
        $stmt->execute([
            ':bid' => $batchId,
            ':sh' => $it['sheet_name'],
            ':rn' => (int) $it['row_number'],
            ':et' => $it['entity_type'],
            ':ext' => $it['external_source_id'],
            ':op' => $it['operation_type'],
            ':st' => $itemStatus,
            ':iid' => $it['internal_entity_id'],
            ':rv' => $it['expected_catalog_row_version'],
            ':code' => $assignedCode,
            ':ec' => $it['error_code'],
            ':em' => $it['error_message'],
        ]);
        return (int) $db->lastInsertId();
    }

    private static function insertExternalMap(
        PDO $db,
        string $sourceSystem,
        string $entityType,
        string $extId,
        int $internalId,
        string $hash,
        int $batchId,
        int $actorUserId
    ): void {
        $stmt = $db->prepare(
            'INSERT INTO cm_external_source_map
                (source_system, source_entity_type, external_source_id, internal_entity_type, internal_entity_id,
                 source_content_hash, import_batch_id, mapping_status, created_by)
             VALUES
                (:sys, :set, :ext, :iet, :iid, :h, :bid, "ACTIVE", :uid)'
        );
        $stmt->execute([
            ':sys' => $sourceSystem,
            ':set' => $entityType,
            ':ext' => $extId,
            ':iet' => $entityType,
            ':iid' => $internalId,
            ':h' => $hash,
            ':bid' => $batchId,
            ':uid' => $actorUserId,
        ]);
    }

    private static function fetchRowVersion(PDO $db, string $table, int $id): ?int
    {
        $stmt = $db->prepare("SELECT row_version FROM {$table} WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (int) $val : null;
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function fetchCatalogSnapshot(PDO $db, string $entityType, int $id): ?array
    {
        $sql = match ($entityType) {
            'CONTROL_FAMILY' => 'SELECT id, family_code, family_name, description, lifecycle_status, row_version FROM cm_control_families WHERE id = :id LIMIT 1',
            'SECURITY_CONTROL' => 'SELECT id, control_id, title, domain, control_type, framework, control_objective, description, approval_status, row_version FROM ce_control_library WHERE id = :id LIMIT 1',
            'CONTROL_MEASURE' => 'SELECT id, measure_code, measure_name, description, measure_type, default_criticality, lifecycle_status, row_version FROM cm_measure_catalog WHERE id = :id LIMIT 1',
            default => null,
        };
        if ($sql === null) {
            return null;
        }
        $stmt = $db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function tableExists(PDO $db, string $table): bool
    {
        $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
        $stmt->execute([':t' => $table]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private static function columnExists(PDO $db, string $table, string $column): bool
    {
        $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c');
        $stmt->execute([':t' => $table, ':c' => $column]);
        return (int) $stmt->fetchColumn() > 0;
    }
}
