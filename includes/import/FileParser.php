<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * FileParser - File Parser Layer for Risk Import Engine
 * 
 * Handles parsing of CSV and XLSX files for risk import
 * Supports header auto-detection, encoding handling, and empty row filtering
 * 
 * @package SimpleRisk
 * @subpackage Import
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

require_once(realpath(__DIR__ . '/../../vendor/autoload.php'));

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class FileParser {
    
    /**
     * Supported file types
     */
    const SUPPORTED_TYPES = ['csv', 'xlsx', 'xls'];
    
    /**
     * Parse a file and return array of row data
     * 
     * @param string $file_path Path to the file to parse
     * @param array $options Parsing options
     *   - 'skip_empty_rows': bool (default: true)
     *   - 'detect_encoding': bool (default: true)
     *   - 'header_row': int (default: 0, 0-based index)
     *   - 'encoding': string (default: 'UTF-8')
     *   - 'file_name': string (optional) Original filename to determine file type
     * 
     * @return array Parsed data with headers and rows
     *   - 'headers': array of column headers
     *   - 'rows': array of row data (associative arrays)
     *   - 'total_rows': total number of data rows
     *   - 'empty_rows': number of empty rows skipped
     *   - 'errors': array of parsing errors
     * 
     * @throws Exception If file cannot be parsed
     */
    public static function parse($file_path, $options = []) {
        $defaults = [
            'skip_empty_rows' => true,
            'detect_encoding' => true,
            'header_row' => 0,
            'encoding' => 'UTF-8'
        ];
        
        $options = array_merge($defaults, $options);
        
        // Validate file exists
        if (!file_exists($file_path)) {
            throw new Exception("File not found: {$file_path}");
        }
        
        // Validate file is readable
        if (!is_readable($file_path)) {
            throw new Exception("File is not readable: {$file_path}");
        }
        
        // Get file extension - use file_name option if provided (for uploaded temp files)
        if (!empty($options['file_name'])) {
            $extension = strtolower(pathinfo($options['file_name'], PATHINFO_EXTENSION));
        } else {
            $extension = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
        }
        
        if (!in_array($extension, self::SUPPORTED_TYPES)) {
            throw new Exception("Unsupported file type: {$extension}. Supported types: " . implode(', ', self::SUPPORTED_TYPES));
        }
        
        $result = [
            'headers' => [],
            'rows' => [],
            'total_rows' => 0,
            'empty_rows' => 0,
            'errors' => []
        ];
        
        try {
            if ($extension === 'csv') {
                $result = self::parseCSV($file_path, $options);
            } else {
                $result = self::parseExcel($file_path, $options);
            }
        } catch (Exception $e) {
            throw new Exception("File parsing failed: " . $e->getMessage());
        }
        
        return $result;
    }
    
    /**
     * Read column headers from a file without parsing all rows
     *
     * @param string $file_path Path to file
     * @param array $options Parsing options (header_row, file_name)
     * @return array Header read result
     *   - 'success': bool
     *   - 'headers': array of column headers
     *   - 'errors': array of error messages
     */
    public static function readHeaders($file_path, $options = []) {
        $defaults = [
            'header_row' => 0,
            'detect_encoding' => true,
            'encoding' => 'UTF-8',
            'file_name' => null
        ];

        $options = array_merge($defaults, $options);
        $result = [
            'success' => false,
            'headers' => [],
            'errors' => []
        ];

        $validation = self::validateFile($file_path, $options['file_name']);
        if (!$validation['valid']) {
            $result['errors'] = $validation['errors'];
            return $result;
        }

        try {
            if (!empty($options['file_name'])) {
                $extension = strtolower(pathinfo($options['file_name'], PATHINFO_EXTENSION));
            } else {
                $extension = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
            }

            if ($extension === 'csv') {
                $headers = self::readCSVHeaders($file_path, $options);
            } else {
                $headers = self::readExcelHeaders($file_path, $options);
            }

            $header_validation = self::validateHeaders($headers);
            if (!$header_validation['valid']) {
                $result['errors'] = $header_validation['errors'];
                return $result;
            }

            $result['success'] = true;
            $result['headers'] = $headers;
        } catch (Exception $e) {
            $result['errors'][] = 'Failed to read headers: ' . $e->getMessage();
        }

        return $result;
    }

    /**
     * Validate parsed column headers
     *
     * @param array $headers Column headers
     * @return array Validation result
     */
    public static function validateHeaders($headers) {
        $result = [
            'valid' => true,
            'errors' => [],
            'warnings' => []
        ];

        if (empty($headers)) {
            $result['valid'] = false;
            $result['errors'][] = 'No column headers found in file';
            return $result;
        }

        if (count($headers) > 200) {
            $result['valid'] = false;
            $result['errors'][] = 'Too many columns (maximum 200)';
            return $result;
        }

        $seen = [];
        foreach ($headers as $index => $header) {
            $header = trim((string)$header);

            if ($header === '') {
                $result['valid'] = false;
                $result['errors'][] = 'Column ' . ($index + 1) . ' has an empty header';
                continue;
            }

            if (strlen($header) > 255) {
                $result['valid'] = false;
                $result['errors'][] = "Column header too long at column " . ($index + 1);
                continue;
            }

            if (strpos($header, "\0") !== false) {
                $result['valid'] = false;
                $result['errors'][] = 'Invalid characters in column header at column ' . ($index + 1);
                continue;
            }

            $normalized = mb_strtolower($header);
            if (isset($seen[$normalized])) {
                $result['valid'] = false;
                $result['errors'][] = "Duplicate column header: '{$header}'";
            } else {
                $seen[$normalized] = true;
            }
        }

        return $result;
    }

    /**
     * Read CSV header row only
     *
     * @param string $file_path Path to CSV file
     * @param array $options Parsing options
     * @return array Headers
     */
    private static function readCSVHeaders($file_path, $options) {
        $temp_file = null;

        if ($options['detect_encoding']) {
            $encoding = self::detectEncoding($file_path);
            if ($encoding && $encoding !== $options['encoding']) {
                $content = file_get_contents($file_path);
                $content = mb_convert_encoding($content, 'UTF-8', $encoding);
                $temp_file = tempnam(sys_get_temp_dir(), 'csv_hdr_');
                file_put_contents($temp_file, $content);
                $file_path = $temp_file;
            }
        }

        $handle = fopen($file_path, 'r');
        if ($handle === false) {
            throw new Exception("Cannot open CSV file: {$file_path}");
        }

        $header_row_index = 0;
        while ($header_row_index < $options['header_row']) {
            fgetcsv($handle);
            $header_row_index++;
        }

        $headers = fgetcsv($handle);
        fclose($handle);

        if ($temp_file && file_exists($temp_file)) {
            unlink($temp_file);
        }

        if ($headers === false) {
            throw new Exception('Cannot read header row from CSV');
        }

        return array_map(function ($header) {
            return trim((string)$header);
        }, $headers);
    }

    /**
     * Read Excel header row only
     *
     * @param string $file_path Path to Excel file
     * @param array $options Parsing options
     * @return array Headers
     */
    private static function readExcelHeaders($file_path, $options) {
        $spreadsheet = IOFactory::load($file_path);
        $worksheet = $spreadsheet->getActiveSheet();
        $rows = $worksheet->toArray();

        if (empty($rows)) {
            throw new Exception('Excel file is empty');
        }

        $header_row_index = $options['header_row'];
        if ($header_row_index >= count($rows)) {
            throw new Exception('Header row index out of bounds');
        }

        return array_map(function ($header) {
            return trim((string)$header);
        }, $rows[$header_row_index]);
    }

    /**
     * Parse CSV file (public API for Step 1)
     * 
     * @param string $file_path Path to CSV file
     * @param array $options Parsing options (optional)
     *   - 'skip_empty_rows': bool (default: true)
     *   - 'detect_encoding': bool (default: true)
     *   - 'header_row': int (default: 0)
     * 
     * @return array Parsed data
     *   - 'headers': array of column headers
     *   - 'rows': array of associative arrays
     *   - 'total_rows': int
     *   - 'empty_rows': int
     *   - 'errors': array
     * 
     * @throws Exception If file cannot be parsed
     */
    public static function parseCSV($file_path, $options = []) {
        $defaults = [
            'skip_empty_rows' => true,
            'detect_encoding' => true,
            'header_row' => 0,
            'encoding' => 'UTF-8'
        ];
        $options = array_merge($defaults, $options);
        return self::_parseCSVInternal($file_path, $options);
    }

    /**
     * Parse CSV file (internal implementation)
     * 
     * @param string $file_path Path to CSV file
     * @param array $options Parsing options
     * @return array Parsed data
     */
    private static function _parseCSVInternal($file_path, $options) {
        $result = [
            'headers' => [],
            'rows' => [],
            'total_rows' => 0,
            'empty_rows' => 0,
            'errors' => []
        ];
        
        // Detect encoding if enabled
        if ($options['detect_encoding']) {
            $encoding = self::detectEncoding($file_path);
            if ($encoding && $encoding !== $options['encoding']) {
                // Convert file to UTF-8
                $content = file_get_contents($file_path);
                $content = mb_convert_encoding($content, 'UTF-8', $encoding);
                $temp_file = tempnam(sys_get_temp_dir(), 'csv_');
                file_put_contents($temp_file, $content);
                $file_path = $temp_file;
            }
        }
        
        // Open file
        $handle = fopen($file_path, 'r');
        if ($handle === false) {
            throw new Exception("Cannot open CSV file: {$file_path}");
        }
        
        // Read header row
        $header_row_index = 0;
        while ($header_row_index < $options['header_row']) {
            fgetcsv($handle);
            $header_row_index++;
        }
        
        $headers = fgetcsv($handle);
        if ($headers === false) {
            fclose($handle);
            throw new Exception("Cannot read header row from CSV");
        }
        
        // Normalize headers
        $result['headers'] = array_map(function($header) {
            return trim((string)$header);
        }, $headers);
        
        // Read data rows
        $row_number = $options['header_row'] + 1;
        while (($row = fgetcsv($handle)) !== false) {
            $row_number++;
            
            // Skip empty rows if enabled
            if ($options['skip_empty_rows'] && self::isEmptyRow($row)) {
                $result['empty_rows']++;
                continue;
            }
            
            // Create associative array
            $row_data = [];
            foreach ($result['headers'] as $index => $header) {
                $row_data[$header] = isset($row[$index]) ? trim((string)$row[$index]) : '';
            }
            
            $result['rows'][] = $row_data;
            $result['total_rows']++;
        }
        
        fclose($handle);
        
        // Clean up temp file if created
        if (isset($temp_file) && file_exists($temp_file)) {
            unlink($temp_file);
        }
        
        return $result;
    }
    
    /**
     * Parse Excel file (XLSX/XLS)
     * 
     * @param string $file_path Path to Excel file
     * @param array $options Parsing options
     * @return array Parsed data
     */
    private static function parseExcel($file_path, $options) {
        $result = [
            'headers' => [],
            'rows' => [],
            'total_rows' => 0,
            'empty_rows' => 0,
            'errors' => []
        ];
        
        // Load spreadsheet
        $spreadsheet = IOFactory::load($file_path);
        $worksheet = $spreadsheet->getActiveSheet();
        
        // Get all rows as array
        $rows = $worksheet->toArray();
        
        if (empty($rows)) {
            throw new Exception("Excel file is empty");
        }
        
        // Extract header row
        $header_row_index = $options['header_row'];
        if ($header_row_index >= count($rows)) {
            throw new Exception("Header row index out of bounds");
        }
        
        $headers = $rows[$header_row_index];
        
        // Normalize headers
        $result['headers'] = array_map(function($header) {
            return trim((string)$header);
        }, $headers);
        
        // Read data rows
        for ($i = $header_row_index + 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            
            // Skip empty rows if enabled
            if ($options['skip_empty_rows'] && self::isEmptyRow($row)) {
                $result['empty_rows']++;
                continue;
            }
            
            // Create associative array
            $row_data = [];
            foreach ($result['headers'] as $index => $header) {
                $value = isset($row[$index]) ? $row[$index] : '';
                
                // Handle Excel dates
                if (is_numeric($value)) {
                    $coordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1) . ($i + 1);
                    $cell = $worksheet->getCell($coordinate);
                    if (Date::isDateTime($cell)) {
                        $value = Date::excelToDateTimeObject($value)->format('Y-m-d');
                    }
                }
                
                $row_data[$header] = trim((string)$value);
            }
            
            $result['rows'][] = $row_data;
            $result['total_rows']++;
        }
        
        return $result;
    }
    
    /**
     * Detect file encoding
     * 
     * @param string $file_path Path to file
     * @return string|false Detected encoding or false
     */
    private static function detectEncoding($file_path) {
        $handle = fopen($file_path, 'r');
        if ($handle === false) {
            return false;
        }
        
        // Read first 1000 bytes for detection
        $sample = fread($handle, 1000);
        fclose($handle);
        
        // Use mb_detect_encoding
        $encodings = ['UTF-8', 'UTF-16', 'UTF-32', 'ISO-8859-1', 'Windows-1252'];
        $detected = mb_detect_encoding($sample, $encodings, true);
        
        return $detected;
    }
    
    /**
     * Check if a row is empty
     * 
     * @param array $row Row data
     * @return bool True if row is empty
     */
    private static function isEmptyRow($row) {
        if (empty($row)) {
            return true;
        }
        
        foreach ($row as $value) {
            if (trim((string)$value) !== '') {
                return false;
            }
        }
        
        return true;
    }
    
    /**
     * Validate file before parsing
     * 
     * @param string $file_path Path to file
     * @param string $file_name Original filename (optional)
     * @return array Validation result
     *   - 'valid': bool
     *   - 'errors': array of error messages
     */
    public static function validateFile($file_path, $file_name = null) {
        $result = [
            'valid' => true,
            'errors' => []
        ];
        
        // Check file exists
        if (!file_exists($file_path)) {
            $result['valid'] = false;
            $result['errors'][] = "File not found: {$file_path}";
            return $result;
        }
        
        // Check file is readable
        if (!is_readable($file_path)) {
            $result['valid'] = false;
            $result['errors'][] = "File is not readable: {$file_path}";
            return $result;
        }
        
        // Check file size (max 10MB)
        $file_size = filesize($file_path);
        if ($file_size > 10 * 1024 * 1024) {
            $result['valid'] = false;
            $result['errors'][] = "File too large (max 10MB): " . self::formatBytes($file_size);
            return $result;
        }
        
        // Check file type
        if ($file_name) {
            $extension = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
        } else {
            $extension = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
        }
        if (!in_array($extension, self::SUPPORTED_TYPES)) {
            $result['valid'] = false;
            $result['errors'][] = "Unsupported file type: {$extension}. Supported: " . implode(', ', self::SUPPORTED_TYPES);
            return $result;
        }
        
        return $result;
    }
    
    /**
     * Format bytes to human readable format
     * 
     * @param int $bytes Number of bytes
     * @return string Formatted string
     */
    private static function formatBytes($bytes) {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, 2) . ' ' . $units[$pow];
    }
}
