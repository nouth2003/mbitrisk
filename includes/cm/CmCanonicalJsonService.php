<?php
declare(strict_types=1);

namespace Cm;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Normalizer;

/**
 * Shared RFC 8785 (JCS) + SQL-Type Canonical JSON Serializer & SHA-256 Hasher.
 *
 * Implements Plan 03 Doc 04 §1 and Doc 05 §3 (15-point specification):
 * - Strict UTF-8 validation (no BOM, rejects invalid UTF-8)
 * - Unicode NFC normalization (\Normalizer::FORM_C)
 * - Recursive UTF-16 code-unit lexicographical object key sort
 * - Exact integer serialization; SQL DECIMAL preserved as fixed-scale canonical string
 * - Explicit TINYINT(1) boolean vs integer map
 * - UTC ISO-8601 timestamps (YYYY-MM-DDTHH:MM:SSZ) and YYYY-MM-DD dates
 * - BLOB columns as {"encoding":"base64","data":"..."} or null
 * - Explicit null preservation (never omitted)
 * - Zero insignificant whitespace
 */
final class CmCanonicalJsonService
{
    /** @var array<string,bool> */
    public const TINYINT_BOOLEAN_COLUMNS = [
        'deleted' => true,
        'is_implicit' => true,
        'governance_ready' => true,
        'evidence_required' => true,
        'mapping_eligible' => true,
        'is_cm_bridge' => true,
        'is_mandatory' => true,
    ];

    /** @var array<string,bool> */
    public const TINYINT_INTEGER_COLUMNS = [
        'control_status' => true,
        'status' => true,
    ];

    /** @var array<string,int> */
    public const DECIMAL_SCALE_COLUMNS = [
        'ce_design_percent' => 4,
        'de_l' => 2,
        'de_i' => 2,
        'weight_l' => 4,
        'weight_i' => 4,
        'mitigation_percent' => 2,
    ];

    /** @var array<string,bool> */
    public const BLOB_COLUMNS = [
        'long_name' => true,
        'description' => true,
        'supplemental_guidance' => true,
    ];

    /** @var array<string,bool> */
    public const DATETIME_COLUMNS = [
        'submission_date' => true,
        'last_audit_date' => true,
        'next_audit_date' => true,
        'created_at' => true,
        'updated_at' => true,
        'approved_at' => true,
        'completed_at' => true,
        'resolved_at' => true,
    ];

    /** @var array<string,bool> */
    public const DATE_COLUMNS = [
        'effective_from' => true,
        'effective_to' => true,
    ];

    /**
     * Normalize a raw string: validate UTF-8, strip UTF-8 BOM if present at start, apply NFC.
     */
    public static function normalizeString(string $value): string
    {
        if (str_starts_with($value, "\xEF\xBB\xBF")) {
            $value = substr($value, 3);
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid UTF-8 byte sequence in canonical JSON input.');
        }
        if (class_exists(Normalizer::class)) {
            $nfc = Normalizer::normalize($value, Normalizer::FORM_C);
            if ($nfc === false) {
                throw new InvalidArgumentException('Unicode NFC normalization failed.');
            }
            return $nfc;
        }
        return $value;
    }

    /**
     * Serialize an associative DB row according to the Doc 05 §3 SQL-type map.
     *
     * @param array<string,mixed> $row
     * @param array<string,bool> $blobCols Override/extra BLOB columns for this table
     * @return array<string,mixed>
     */
    public static function normalizeSqlRow(array $row, array $blobCols = []): array
    {
        $out = [];
        foreach ($row as $col => $val) {
            $colStr = (string) $col;
            if ($val === null) {
                $out[$colStr] = null;
                continue;
            }
            if (isset($blobCols[$colStr])) {
                $out[$colStr] = [
                    'encoding' => 'base64',
                    'data' => base64_encode((string) $val),
                ];
                continue;
            }
            if (isset(self::TINYINT_BOOLEAN_COLUMNS[$colStr])) {
                $out[$colStr] = ((int) $val) !== 0;
                continue;
            }
            if (isset(self::TINYINT_INTEGER_COLUMNS[$colStr])) {
                $out[$colStr] = (int) $val;
                continue;
            }
            if (isset(self::DECIMAL_SCALE_COLUMNS[$colStr])) {
                $scale = self::DECIMAL_SCALE_COLUMNS[$colStr];
                $out[$colStr] = self::formatDecimalString((string) $val, $scale);
                continue;
            }
            if (isset(self::DATETIME_COLUMNS[$colStr])) {
                $out[$colStr] = self::formatUtcDatetime((string) $val);
                continue;
            }
            if (isset(self::DATE_COLUMNS[$colStr])) {
                $out[$colStr] = self::formatSqlDate((string) $val);
                continue;
            }
            if (is_int($val)) {
                $out[$colStr] = $val;
                continue;
            }
            if (is_bool($val)) {
                $out[$colStr] = $val;
                continue;
            }
            if (is_string($val) && preg_match('/^-?(0|[1-9][0-9]*)$/', $val) && (
                $colStr === 'id' || str_ends_with($colStr, '_id') || $colStr === 'row_version'
                || $colStr === 'version' || $colStr === 'display_order' || $colStr === 'created_by'
                || $colStr === 'updated_by' || $colStr === 'approved_by'
            )) {
                $out[$colStr] = (int) $val;
                continue;
            }
            $out[$colStr] = self::normalizeString((string) $val);
        }
        return $out;
    }

    /**
     * Format a SQL DECIMAL value as a fixed-scale canonical string without IEEE-754 float conversion.
     */
    public static function formatDecimalString(string $raw, int $scale): string
    {
        $s = trim($raw);
        if ($s === '' || !preg_match('/^([+-])?(\d+)(?:\.(\d+))?$/', $s, $m)) {
            throw new InvalidArgumentException("Invalid SQL DECIMAL value: {$raw}");
        }
        $sign = ($m[1] === '-') ? '-' : '';
        $intPart = ltrim($m[2], '0');
        if ($intPart === '') {
            $intPart = '0';
        }
        $fracPart = $m[3] ?? '';
        if (strlen($fracPart) > $scale) {
            $fracPart = substr($fracPart, 0, $scale);
        } else {
            $fracPart = str_pad($fracPart, $scale, '0', STR_PAD_RIGHT);
        }
        if ($intPart === '0' && ($scale === 0 || trim($fracPart, '0') === '')) {
            $sign = '';
        }
        return $scale > 0 ? "{$sign}{$intPart}.{$fracPart}" : "{$sign}{$intPart}";
    }

    public static function formatUtcDatetime(string $raw): string
    {
        $s = trim($raw);
        if ($s === '' || $s === '0000-00-00 00:00:00') {
            return '1970-01-01T00:00:00Z';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $s)) {
            return $s;
        }
        $dt = new DateTimeImmutable($s, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    public static function formatSqlDate(string $raw): string
    {
        $s = trim($raw);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m)) {
            return $m[1];
        }
        $dt = new DateTimeImmutable($s, new DateTimeZone('UTC'));
        return $dt->format('Y-m-d');
    }

    /**
     * Canonicalize any PHP value into an RFC 8785 (JCS) UTF-8 JSON string.
     */
    public static function canonicalize(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('Non-finite float not allowed in RFC 8785 canonical JSON.');
            }
            if ($value === 0.0) {
                return '0';
            }
            $encoded = json_encode($value, JSON_THROW_ON_ERROR);
            return $encoded;
        }
        if (is_string($value)) {
            return self::encodeString(self::normalizeString($value));
        }
        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }
            if (array_is_list($value)) {
                $parts = [];
                foreach ($value as $item) {
                    $parts[] = self::canonicalize($item);
                }
                return '[' . implode(',', $parts) . ']';
            }
            // Associative array -> JSON Object sorted by UTF-16 code units (RFC 8785 §3.2.3)
            $normalizedKeys = [];
            foreach ($value as $k => $v) {
                $nk = self::normalizeString((string) $k);
                $normalizedKeys[$nk] = $v;
            }
            $keys = array_keys($normalizedKeys);
            usort($keys, static function (string $a, string $b): int {
                $ua = mb_convert_encoding($a, 'UTF-16BE', 'UTF-8');
                $ub = mb_convert_encoding($b, 'UTF-16BE', 'UTF-8');
                return strcmp($ua, $ub);
            });
            $parts = [];
            foreach ($keys as $k) {
                $parts[] = self::encodeString($k) . ':' . self::canonicalize($normalizedKeys[$k]);
            }
            return '{' . implode(',', $parts) . '}';
        }
        throw new InvalidArgumentException('Unsupported type for canonical JSON: ' . gettype($value));
    }

    /**
     * Compute 64-char lowercase SHA-256 hex digest of the RFC 8785 canonical JSON.
     */
    public static function sha256(mixed $value): string
    {
        return hash('sha256', self::canonicalize($value));
    }

    /**
     * Compute canonical source content hash for Import V2 (Doc 04 §1).
     *
     * @param string $entityType CONTROL_FAMILY|SECURITY_CONTROL|CONTROL_MEASURE
     * @param array<string,mixed> $fields
     */
    public static function hashImportSource(string $entityType, array $fields): string
    {
        $allow = match (strtoupper($entityType)) {
            'CONTROL_FAMILY' => ['family_name', 'description'],
            'SECURITY_CONTROL' => ['title', 'domain', 'control_type', 'framework', 'control_objective', 'description'],
            'CONTROL_MEASURE' => ['measure_name', 'measure_type', 'default_criticality', 'implementation_requirement', 'expected_outcome', 'evidence_requirement', 'description'],
            default => throw new InvalidArgumentException("Unsupported entity type for source hashing: {$entityType}"),
        };
        $payload = [];
        foreach ($allow as $k) {
            $v = $fields[$k] ?? null;
            if (is_string($v)) {
                $v = trim($v);
                $payload[$k] = $v === '' ? null : self::normalizeString($v);
            } else {
                $payload[$k] = $v;
            }
        }
        return self::sha256($payload);
    }

    /**
     * RFC 8785 minimal string escaping (do not escape '/' or non-ASCII UTF-8).
     */
    private static function encodeString(string $s): string
    {
        return json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
