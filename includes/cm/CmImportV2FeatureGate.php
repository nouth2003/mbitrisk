<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/CmImportV2SchemaSpec.php';

class CmFeatureDisabledException extends RuntimeException
{
    private string $errorCode;

    public function __construct(string $errorCode, string $message)
    {
        parent::__construct($message, 503);
        $this->errorCode = $errorCode;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}

/**
 * Fail-Closed Feature Gate & Exact Migration 152 Schema-Readiness Guard (FG-AUD-02 / AUD-R1-02).
 */
final class CmImportV2FeatureGate
{
    public const SETTING_NAME = 'cm_import_v2_enabled';

    public const CODE_ENABLED = 'ENABLED';
    public const CODE_DISABLED = 'CM_IMPORT_V2_DISABLED';
    public const CODE_SCHEMA_UNAVAILABLE = 'CM_IMPORT_V2_SCHEMA_UNAVAILABLE';

    /** @var string[] */
    public const REQUIRED_TABLES = [
        'cm_external_source_map',
        'cm_import_batches',
        'cm_import_batch_items',
        'cm_deletion_snapshots',
    ];

    /**
     * Evaluate server-side feature flag + exact Migration 152 schema readiness (read-only, zero DDL).
     *
     * @param array<string,mixed>|null $specOverride Optional spec override for automated fault-injection tests only.
     * @return array{enabled:bool,flag_enabled:bool,schema_ready:bool,spec_version:string,diagnostics:string[],error_code:string,message:string}
     */
    public static function evaluate(PDO $db, ?array $specOverride = null): array
    {
        $spec = $specOverride ?? CmImportV2SchemaSpec::getSpecification();
        $specVer = (string) ($spec['spec_version'] ?? CmImportV2SchemaSpec::SPEC_VERSION);
        try {
            $flagRaw = self::readSetting($db, self::SETTING_NAME);
            $flagEnabled = ($flagRaw === '1');
            if (!$flagEnabled) {
                return [
                    'enabled' => false,
                    'flag_enabled' => false,
                    'schema_ready' => false,
                    'spec_version' => $specVer,
                    'diagnostics' => ['feature_flag_disabled'],
                    'error_code' => self::CODE_DISABLED,
                    'message' => 'Control Management Import V2 is currently disabled.',
                ];
            }

            $issues = self::validateSchema($db, $spec);
            if ($issues !== []) {
                return [
                    'enabled' => false,
                    'flag_enabled' => true,
                    'schema_ready' => false,
                    'spec_version' => $specVer,
                    'diagnostics' => $issues,
                    'error_code' => self::CODE_SCHEMA_UNAVAILABLE,
                    'message' => 'Control Management Import V2 schema prerequisites are unavailable.',
                ];
            }

            return [
                'enabled' => true,
                'flag_enabled' => true,
                'schema_ready' => true,
                'spec_version' => $specVer,
                'diagnostics' => [],
                'error_code' => self::CODE_ENABLED,
                'message' => 'Enabled.',
            ];
        } catch (Throwable $e) {
            return [
                'enabled' => false,
                'flag_enabled' => false,
                'schema_ready' => false,
                'spec_version' => $specVer,
                'diagnostics' => ['db_evaluation_exception'],
                'error_code' => self::CODE_DISABLED,
                'message' => 'Control Management Import V2 is currently unavailable.',
            ];
        }
    }

    public static function assertEnabled(PDO $db): void
    {
        $state = self::evaluate($db);
        if (!$state['enabled']) {
            throw new CmFeatureDisabledException($state['error_code'], $state['message']);
        }
    }

    /**
     * Conservative SQL generated-expression normalizer (AUD-R1-02).
     * Strips ONLY insignificant whitespace and backticks around simple identifiers.
     * Preserves ALL function calls, CASE/WHEN/THEN/ELSE/END, NULL semantics, string literals,
     * operators, and argument order. Never equates semantically different expressions.
     */
    public static function normalizeGeneratedExpression(string $expr): string
    {
        $trimmed = trim($expr);
        if ($trimmed === '') {
            return '';
        }
        // Preserve single-quoted string literals verbatim while normalizing unquoted SQL tokens
        $parts = preg_split("/('(?:\\\\'|[^'])*')/", $trimmed, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return $trimmed;
        }
        $out = '';
        foreach ($parts as $idx => $part) {
            if ($idx % 2 === 1) {
                $out .= $part; // String literal preserved verbatim (case-sensitive!)
                continue;
            }
            // Strip backticks only around simple ASCII identifiers (`col_name` -> col_name)
            $p = preg_replace('/`([a-zA-Z0-9_]+)`/', '$1', $part) ?? $part;
            $p = strtolower($p);
            $p = preg_replace('/\s+/', ' ', $p) ?? $p;
            $p = preg_replace('/\s*([(),=])\s*/', '$1', $p) ?? $p;
            $out .= $p;
        }
        return trim($out);
    }

    private static function readSetting(PDO $db, string $name): ?string
    {
        $stmt = $db->prepare('SELECT value FROM settings WHERE name = :n LIMIT 1');
        $stmt->execute([':n' => $name]);
        $val = $stmt->fetchColumn();
        if ($val === false || $val === null) {
            return null;
        }
        return trim((string) $val);
    }

    /**
     * Read-only information_schema + migration version verification (ZERO DDL).
     *
     * @param array<string,mixed> $spec
     * @param array{skip_migration_version_check?:bool} $options
     * @return string[]
     */
    public static function validateSchema(PDO $db, array $spec, array $options = []): array
    {
        $issues = [];

        // 1. Approved migration version check (unless explicitly skipped by authoritative marker recorder pre-check)
        if (empty($options['skip_migration_version_check'])) {
            $migSetting = (string) ($spec['migration_setting'] ?? CmImportV2SchemaSpec::MIGRATION_SETTING_NAME);
            $expectedVer = (string) ($spec['approved_migration_version'] ?? CmImportV2SchemaSpec::APPROVED_MIGRATION_VERSION);
            $actualVer = self::readSetting($db, $migSetting);
            if ($actualVer !== $expectedVer) {
                $issues[] = "migration_version_mismatch:{$migSetting}";
            }
        }

        $tablesSpec = is_array($spec['tables'] ?? null) ? $spec['tables'] : [];
        if ($tablesSpec === []) {
            $issues[] = 'empty_schema_spec';
            return $issues;
        }

        $tableNames = array_keys($tablesSpec);
        $ph = implode(',', array_fill(0, count($tableNames), '?'));

        // 2. Table existence & InnoDB storage engine
        $tStmt = $db->prepare("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$ph})");
        $tStmt->execute($tableNames);
        $presentTables = [];
        foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $presentTables[strtolower((string) $r['TABLE_NAME'])] = (string) ($r['ENGINE'] ?? '');
        }
        foreach ($tablesSpec as $tName => $tDef) {
            $tl = strtolower($tName);
            if (!isset($presentTables[$tl])) {
                $issues[] = "missing_table:{$tName}";
                continue;
            }
            $reqEngine = (string) ($tDef['engine'] ?? 'InnoDB');
            if (strcasecmp($presentTables[$tl], $reqEngine) !== 0) {
                $issues[] = "wrong_engine:{$tName}";
            }
        }
        if (count(array_filter($issues, static fn(string $i): bool => str_starts_with($i, 'missing_table:'))) > 0) {
            return $issues;
        }

        // 3. Exact COLUMN_TYPE (length/precision/scale/UNSIGNED/ENUM), nullability, default, generated expression
        $cStmt = $db->prepare("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$ph})");
        $cStmt->execute($tableNames);
        $actualCols = [];
        foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $actualCols[strtolower((string) $r['TABLE_NAME'])][strtolower((string) $r['COLUMN_NAME'])] = $r;
        }

        foreach ($tablesSpec as $tName => $tDef) {
            $tl = strtolower($tName);
            foreach (($tDef['columns'] ?? []) as $colName => $cDef) {
                $cl = strtolower($colName);
                if (!isset($actualCols[$tl][$cl])) {
                    $issues[] = "missing_column:{$tName}.{$colName}";
                    continue;
                }
                $ac = $actualCols[$tl][$cl];
                $expColType = strtolower(trim((string) ($cDef['column_type'] ?? '')));
                $actColType = strtolower(trim((string) ($ac['COLUMN_TYPE'] ?? '')));
                if ($expColType !== '' && $actColType !== $expColType) {
                    $issues[] = "column_type_mismatch:{$tName}.{$colName}";
                }
                if (strtoupper((string) $ac['IS_NULLABLE']) !== strtoupper((string) $cDef['nullable'])) {
                    $issues[] = "column_nullability_mismatch:{$tName}.{$colName}";
                }
                if (array_key_exists('default', $cDef)) {
                    $rawDef = $ac['COLUMN_DEFAULT'];
                    $normDef = $rawDef === null ? null : trim((string) $rawDef, "'");
                    if ($normDef !== (string) $cDef['default']) {
                        $issues[] = "column_default_mismatch:{$tName}.{$colName}";
                    }
                }
                if (!empty($cDef['generated'])) {
                    $actExpr = self::normalizeGeneratedExpression((string) ($ac['GENERATION_EXPRESSION'] ?? ''));
                    if ($actExpr === '') {
                        $issues[] = "missing_generated_column:{$tName}.{$colName}";
                    } elseif (!empty($cDef['generated_expression'])) {
                        $expExpr = self::normalizeGeneratedExpression((string) $cDef['generated_expression']);
                        if ($actExpr !== $expExpr) {
                            $issues[] = "generated_expression_mismatch:{$tName}.{$colName}";
                        }
                    }
                }
            }
        }

        // 4. Primary keys, unique indexes, supporting indexes (exact column order & INDEX_TYPE)
        $sStmt = $db->prepare("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$ph}) ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX");
        $sStmt->execute($tableNames);
        $actualIdx = [];
        foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $tl = strtolower((string) $r['TABLE_NAME']);
            $in = strtolower((string) $r['INDEX_NAME']);
            $actualIdx[$tl][$in]['non_unique'] = (int) $r['NON_UNIQUE'];
            $actualIdx[$tl][$in]['type'] = strtoupper((string) ($r['INDEX_TYPE'] ?? ''));
            $actualIdx[$tl][$in]['cols'][] = strtolower((string) $r['COLUMN_NAME']);
        }

        foreach ($tablesSpec as $tName => $tDef) {
            $tl = strtolower($tName);
            $reqPk = array_map('strtolower', (array) ($tDef['primary_key'] ?? []));
            if ($reqPk !== [] && (($actualIdx[$tl]['primary']['cols'] ?? []) !== $reqPk)) {
                $issues[] = "primary_key_mismatch:{$tName}";
            }
            foreach (($tDef['unique_indexes'] ?? []) as $idxName => $idxSpec) {
                $il = strtolower($idxName);
                $reqCols = array_map('strtolower', (array) ($idxSpec['cols'] ?? $idxSpec));
                $reqType = strtoupper((string) ($idxSpec['type'] ?? 'BTREE'));
                if (!isset($actualIdx[$tl][$il])
                    || ($actualIdx[$tl][$il]['non_unique'] ?? 1) !== 0
                    || ($actualIdx[$tl][$il]['cols'] ?? []) !== $reqCols
                    || ($actualIdx[$tl][$il]['type'] ?? '') !== $reqType
                ) {
                    $issues[] = "missing_or_invalid_unique_index:{$tName}.{$idxName}";
                }
            }
            foreach (($tDef['supporting_indexes'] ?? []) as $idxName => $idxSpec) {
                $il = strtolower($idxName);
                $reqCols = array_map('strtolower', (array) ($idxSpec['cols'] ?? $idxSpec));
                $reqType = strtoupper((string) ($idxSpec['type'] ?? 'BTREE'));
                if (!isset($actualIdx[$tl][$il])
                    || ($actualIdx[$tl][$il]['cols'] ?? []) !== $reqCols
                    || ($actualIdx[$tl][$il]['type'] ?? '') !== $reqType
                ) {
                    $issues[] = "missing_or_invalid_index:{$tName}.{$idxName}";
                }
            }
        }

        // 5. Foreign keys & referential actions (DELETE_RULE & UPDATE_RULE)
        $fkStmt = $db->prepare(
            "SELECT rc.CONSTRAINT_NAME, rc.TABLE_NAME, rc.REFERENCED_TABLE_NAME, rc.DELETE_RULE, rc.UPDATE_RULE,
                    kcu.COLUMN_NAME, kcu.REFERENCED_COLUMN_NAME
             FROM information_schema.REFERENTIAL_CONSTRAINTS rc
             INNER JOIN information_schema.KEY_COLUMN_USAGE kcu
               ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA
              AND kcu.TABLE_NAME = rc.TABLE_NAME
              AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME
             WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME IN ({$ph})"
        );
        $fkStmt->execute($tableNames);
        $actualFks = [];
        foreach ($fkStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $actualFks[strtolower((string) $r['TABLE_NAME'])][strtolower((string) $r['CONSTRAINT_NAME'])] = $r;
        }
        foreach ($tablesSpec as $tName => $tDef) {
            $tl = strtolower($tName);
            foreach (($tDef['foreign_keys'] ?? []) as $fkName => $fkDef) {
                $fl = strtolower($fkName);
                $afk = $actualFks[$tl][$fl] ?? null;
                if ($afk === null
                    || strtolower((string) $afk['COLUMN_NAME']) !== strtolower((string) $fkDef['column'])
                    || strtolower((string) $afk['REFERENCED_TABLE_NAME']) !== strtolower((string) $fkDef['referenced_table'])
                    || strtolower((string) $afk['REFERENCED_COLUMN_NAME']) !== strtolower((string) $fkDef['referenced_column'])
                    || strtoupper((string) $afk['DELETE_RULE']) !== strtoupper((string) $fkDef['delete_rule'])
                    || (!empty($fkDef['update_rule']) && strtoupper((string) $afk['UPDATE_RULE']) !== strtoupper((string) $fkDef['update_rule']))
                ) {
                    $issues[] = "missing_or_invalid_fk:{$tName}.{$fkName}";
                }
            }
        }

        // 6. Required cross-table generated columns (active_pair_key) with exact COLUMN_TYPE & normalized expression
        $crossGen = is_array($spec['cross_table_generated_columns'] ?? null) ? $spec['cross_table_generated_columns'] : [];
        if ($crossGen !== []) {
            $ctNames = array_keys($crossGen);
            $cph = implode(',', array_fill(0, count($ctNames), '?'));
            $cgStmt = $db->prepare("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, GENERATION_EXPRESSION, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$cph})");
            $cgStmt->execute($ctNames);
            $cgMap = [];
            foreach ($cgStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cgMap[strtolower((string) $r['TABLE_NAME'])][strtolower((string) $r['COLUMN_NAME'])] = $r;
            }
            foreach ($crossGen as $ct => $cols) {
                $ctl = strtolower($ct);
                foreach ((array) $cols as $k => $v) {
                    $cn = is_int($k) ? (string) $v : (string) $k;
                    $cDef = is_array($v) ? $v : [];
                    $cnl = strtolower($cn);
                    $row = $cgMap[$ctl][$cnl] ?? null;
                    if ($row === null) {
                        $issues[] = "missing_generated_column:{$ct}.{$cn}";
                        continue;
                    }
                    $actType = strtolower(trim((string) ($row['COLUMN_TYPE'] ?? '')));
                    $expType = strtolower(trim((string) ($cDef['column_type'] ?? '')));
                    if ($expType !== '' && $actType !== $expType) {
                        $issues[] = "column_type_mismatch:{$ct}.{$cn}";
                    }
                    $actExpr = self::normalizeGeneratedExpression((string) ($row['GENERATION_EXPRESSION'] ?? ''));
                    if ($actExpr === '') {
                        $issues[] = "missing_generated_column:{$ct}.{$cn}";
                    } elseif (!empty($cDef['generated_expression'])) {
                        $expExpr = self::normalizeGeneratedExpression((string) $cDef['generated_expression']);
                        if ($actExpr !== $expExpr) {
                            $issues[] = "generated_expression_mismatch:{$ct}.{$cn}";
                        }
                    }
                }
            }
        }

        return $issues;
    }
}
