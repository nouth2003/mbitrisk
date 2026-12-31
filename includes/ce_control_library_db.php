<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_control_library_translations.php');

const CE_P5_SETTING_ENABLED = 'ce_p5_risk_intelligence_enabled';
const CE_P5_TARGET_MODE_SETTING = 'ce_target_calculation_mode';
const CE_CONTROL_LIBRARY_DEFAULT_LIMIT = 12;
const CE_CONTROL_TYPES = ['preventive', 'detective', 'corrective'];
const CE_CSF_FUNCTIONS = ['identify', 'protect', 'detect', 'respond', 'recover'];
const CE_OPERATIONAL_CAPABILITIES = ['governance', 'asset_management', 'protection', 'defense', 'resilience'];
const CE_SECURITY_DOMAINS = ['governance_ecosystem', 'protection', 'defense', 'resilience'];
const CE_CONTROL_CATEGORY_TYPES = ['Technical', 'Operational', 'Management'];
const CE_PROTECTION_LEVELS = ['low', 'medium', 'high'];

const CE_CONTROL_LIBRARY_LOOKUP_CLASS = 'ce_control_library_class';
const CE_CONTROL_LIBRARY_LOOKUP_TYPE = 'ce_control_library_type';
const CE_CONTROL_LIBRARY_LOOKUP_CSF = 'ce_control_library_csf_function';
const CE_CONTROL_LIBRARY_LOOKUP_OPERATIONAL = 'ce_control_library_operational_capability';
const CE_CONTROL_LIBRARY_LOOKUP_SECURITY_DOMAIN = 'ce_control_library_security_domain';
const CE_CONTROL_LIBRARY_LOOKUP_PROTECTION = 'ce_control_library_protection_level';

/**
 * Lookup tables managed via admin/add_remove_values.php (value + name).
 *
 * @return array<string, array<int, string>>
 */
function ce_control_library_lookup_seed_map(): array
{
    return [
        CE_CONTROL_LIBRARY_LOOKUP_CLASS => CE_CONTROL_TYPES,
        CE_CONTROL_LIBRARY_LOOKUP_TYPE => CE_CONTROL_CATEGORY_TYPES,
        CE_CONTROL_LIBRARY_LOOKUP_CSF => CE_CSF_FUNCTIONS,
        CE_CONTROL_LIBRARY_LOOKUP_OPERATIONAL => CE_OPERATIONAL_CAPABILITIES,
        CE_CONTROL_LIBRARY_LOOKUP_SECURITY_DOMAIN => CE_SECURITY_DOMAINS,
        CE_CONTROL_LIBRARY_LOOKUP_PROTECTION => CE_PROTECTION_LEVELS,
    ];
}

function ce_control_library_ensure_lookup_tables(): void
{
    static $done = false;
    if ($done || !function_exists('table_exists')) {
        return;
    }

    $db = db_open();
    foreach (ce_control_library_lookup_seed_map() as $table => $seed_values) {
        if (!table_exists($table)) {
            $db->exec("
                CREATE TABLE IF NOT EXISTS `{$table}` (
                    `value` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `name` VARCHAR(128) NOT NULL,
                    UNIQUE KEY uk_{$table}_name (`name`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $stmt = $db->prepare("INSERT IGNORE INTO `{$table}` (`name`) VALUES (:name)");
            foreach ($seed_values as $seed_value) {
                $stmt->execute([':name' => (string) $seed_value]);
            }
        }
    }

    ce_control_library_ensure_varchar_classification_columns($db);
    ce_control_library_reset_schema_cache();
    db_close($db);
    $done = true;
}

function ce_control_library_ensure_varchar_classification_columns(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }

    ce_control_library_reset_schema_cache();

    if (!function_exists('field_exists_in_table') || !field_exists_in_table('control_type', 'ce_control_library')) {
        return;
    }

    $mods = [
        'control_type' => 'VARCHAR(128) NULL DEFAULT NULL',
        'csf_function' => 'VARCHAR(128) NULL DEFAULT NULL',
        'operational_capability' => 'VARCHAR(128) NULL DEFAULT NULL',
        'security_domain' => 'VARCHAR(128) NULL DEFAULT NULL',
        'confidentiality_impact' => "VARCHAR(32) NOT NULL DEFAULT 'medium'",
        'integrity_impact' => "VARCHAR(32) NOT NULL DEFAULT 'medium'",
        'availability_impact' => "VARCHAR(32) NOT NULL DEFAULT 'medium'",
    ];

    foreach ($mods as $column => $definition) {
        if (!field_exists_in_table($column, 'ce_control_library')) {
            continue;
        }
        try {
            $db->exec("ALTER TABLE ce_control_library MODIFY `{$column}` {$definition}");
        } catch (Throwable $e) {
            // Column may already be widened.
        }
    }

    ce_control_library_reset_schema_cache();
    $done = true;
}

/**
 * @return array<int, string>
 */
function ce_control_library_lookup_options(string $table, array $fallback): array
{
    ce_control_library_ensure_lookup_tables();
    if (!function_exists('table_exists') || !table_exists($table)) {
        return $fallback;
    }
    if (!function_exists('get_table')) {
        require_once realpath(__DIR__ . '/functions.php');
    }

    $names = [];
    foreach (get_table($table) as $row) {
        $name = trim((string) ($row['name'] ?? ''));
        if ($name !== '' && !in_array($name, $names, true)) {
            $names[] = $name;
        }
    }

    return $names !== [] ? $names : $fallback;
}

/**
 * @return array<int, string>
 */
function ce_control_library_lookup_allowed(string $table, array $fallback): array
{
    $allowed = [];
    foreach (ce_control_library_lookup_options($table, $fallback) as $option) {
        $normalized = strtolower(trim((string) $option));
        if ($normalized !== '' && !in_array($normalized, $allowed, true)) {
            $allowed[] = $normalized;
        }
    }

    return $allowed !== [] ? $allowed : array_values(array_map(
        static fn ($v) => strtolower(trim((string) $v)),
        $fallback
    ));
}

function ce_control_library_format_option_label(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (str_contains($value, '_')) {
        return ucwords(str_replace('_', ' ', $value));
    }

    return ucfirst($value);
}

/** @return array<int, string> */
function ce_control_library_execution_class_options(): array
{
    return ce_control_library_lookup_options(CE_CONTROL_LIBRARY_LOOKUP_CLASS, CE_CONTROL_TYPES);
}

/** @return array<int, string> */
function ce_control_library_category_type_options(): array
{
    return ce_control_library_lookup_options(CE_CONTROL_LIBRARY_LOOKUP_TYPE, CE_CONTROL_CATEGORY_TYPES);
}

/** @return array<int, string> */
function ce_control_library_csf_function_options(): array
{
    return ce_control_library_lookup_options(CE_CONTROL_LIBRARY_LOOKUP_CSF, CE_CSF_FUNCTIONS);
}

/** @return array<int, string> */
function ce_control_library_operational_capability_options(): array
{
    return ce_control_library_lookup_options(CE_CONTROL_LIBRARY_LOOKUP_OPERATIONAL, CE_OPERATIONAL_CAPABILITIES);
}

/** @return array<int, string> */
function ce_control_library_security_domain_options(): array
{
    return ce_control_library_lookup_options(CE_CONTROL_LIBRARY_LOOKUP_SECURITY_DOMAIN, CE_SECURITY_DOMAINS);
}

/** @return array<int, string> */
function ce_control_library_protection_level_options(): array
{
    return ce_control_library_lookup_options(CE_CONTROL_LIBRARY_LOOKUP_PROTECTION, CE_PROTECTION_LEVELS);
}

function ce_p5_risk_intelligence_enabled(): bool
{
    if (!function_exists('table_exists') || !table_exists('ce_control_library')) {
        return false;
    }
    if (!function_exists('get_setting')) {
        return true;
    }
    $v = get_setting(CE_P5_SETTING_ENABLED);
    if ($v === null || $v === '') {
        return true;
    }

    return $v === '1';
}

function ce_p5_target_calculation_mode(): string
{
    $requested = 'independent';
    if (function_exists('get_setting')) {
        $raw = (string) (get_setting(CE_P5_TARGET_MODE_SETTING) ?? 'independent');
        if ($raw !== '') {
            $requested = strtolower(trim($raw));
        }
    }

    if ($requested !== 'independent') {
        if (!empty($GLOBALS['ce_target_mode_strict'])) {
            throw new InvalidArgumentException(
                'Phase 3 Target mode lock: only independent is allowed (got "' . $requested . '").'
            );
        }
        if (function_exists('write_debug_log')) {
            write_debug_log(
                'Phase 3: ce_target_calculation_mode="' . $requested . '" forced to independent'
            );
        }
        if (function_exists('update_or_insert_setting') && in_array($requested, ['union', 'incremental'], true)) {
            update_or_insert_setting(CE_P5_TARGET_MODE_SETTING, 'independent');
        }
    }

    return 'independent';
}

function ce_p5_target_mode_is_independent(): bool
{
    return ce_p5_target_calculation_mode() === 'independent';
}

/**
 * Ensure metadata schema exists (idempotent migration from legacy CE-scoring columns).
 */
function ce_control_library_migrate_schema_if_needed(): bool
{
    static $done = false;
    if ($done) {
        return true;
    }

    if (!function_exists('table_exists') || !table_exists('ce_control_library')) {
        return false;
    }

    if (!function_exists('field_exists_in_table')) {
        return false;
    }

    ce_control_library_ensure_lookup_tables();
    ce_control_library_translations_ensure_schema();
    ce_control_library_translations_migrate_seed_if_needed();

    $db = db_open();
    $legacy = field_exists_in_table('base_CE_L', 'ce_control_library')
        || field_exists_in_table('name', 'ce_control_library');

    if (!$legacy && field_exists_in_table('title', 'ce_control_library')) {
        ce_control_library_ensure_metadata_schema_columns($db);
        db_close($db);
        $done = true;

        return true;
    }

    if (!$legacy && !field_exists_in_table('title', 'ce_control_library')) {
        $db->exec("
            CREATE TABLE IF NOT EXISTS ce_control_library (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                control_id VARCHAR(64) NOT NULL,
                title VARCHAR(255) NOT NULL,
                description TEXT NULL,
                framework VARCHAR(128) NOT NULL DEFAULT 'ISO 27001',
                domain VARCHAR(128) NOT NULL DEFAULT '',
                control_class VARCHAR(255) NULL,
                control_type ENUM('preventive','detective','corrective') NOT NULL DEFAULT 'preventive',
                csf_function ENUM('identify','protect','detect','respond','recover') NOT NULL DEFAULT 'protect',
                operational_capability ENUM('governance','asset_management','protection','defense','resilience') NOT NULL DEFAULT 'protection',
                security_domain ENUM('governance_ecosystem','protection','defense','resilience') NOT NULL DEFAULT 'protection',
                category VARCHAR(128) NULL,
                confidentiality_impact ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
                integrity_impact ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
                availability_impact ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
                tags JSON NULL,
                threat_ids JSON NULL,
                threats JSON NULL,
                use_cases TEXT NULL,
                implementation_guidance TEXT NULL,
                ai_summary TEXT NULL,
                ai_context TEXT NULL,
                ai_keywords JSON NULL,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                is_custom TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uk_ce_lib_control_id (control_id),
                KEY idx_ce_lib_framework (framework),
                KEY idx_ce_lib_domain (domain),
                KEY idx_ce_lib_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        ce_control_library_reset_schema_cache();
        db_close($db);
        $done = true;
        return true;
    }

    $adds = [
        "ADD COLUMN title VARCHAR(255) NULL AFTER control_id",
        "ADD COLUMN description TEXT NULL",
        "ADD COLUMN framework VARCHAR(128) NOT NULL DEFAULT 'ISO 27001'",
        "ADD COLUMN control_class VARCHAR(255) NULL",
        "ADD COLUMN control_type ENUM('preventive','detective','corrective') NULL DEFAULT NULL",
        "ADD COLUMN csf_function ENUM('identify','protect','detect','respond','recover') NULL DEFAULT NULL",
        "ADD COLUMN operational_capability ENUM('governance','asset_management','protection','defense','resilience') NULL DEFAULT NULL",
        "ADD COLUMN security_domain ENUM('governance_ecosystem','protection','defense','resilience') NULL DEFAULT NULL",
        "ADD COLUMN category VARCHAR(128) NULL",
        "ADD COLUMN confidentiality_impact ENUM('low','medium','high') NOT NULL DEFAULT 'medium'",
        "ADD COLUMN integrity_impact ENUM('low','medium','high') NOT NULL DEFAULT 'medium'",
        "ADD COLUMN availability_impact ENUM('low','medium','high') NOT NULL DEFAULT 'medium'",
        "ADD COLUMN tags JSON NULL",
        "ADD COLUMN threat_ids JSON NULL",
        "ADD COLUMN threats JSON NULL",
        "ADD COLUMN use_cases TEXT NULL",
        "ADD COLUMN implementation_guidance TEXT NULL",
        "ADD COLUMN ai_summary TEXT NULL",
        "ADD COLUMN ai_context TEXT NULL",
        "ADD COLUMN ai_keywords JSON NULL",
        "ADD COLUMN is_custom TINYINT(1) NOT NULL DEFAULT 0",
        "ADD COLUMN updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP",
    ];

    foreach ($adds as $sql) {
        $col = preg_match('/ADD COLUMN `?([a-z_]+)`?/i', $sql, $m) ? $m[1] : '';
        if ($col !== '' && field_exists_in_table($col, 'ce_control_library')) {
            continue;
        }
        try {
            $db->exec('ALTER TABLE ce_control_library ' . $sql);
        } catch (Throwable $e) {
            // Column may already exist under different detection timing.
        }
    }

    ce_control_library_reset_schema_cache();

    // Widen legacy VARCHAR columns before data backfill (domain was VARCHAR(8)).
    foreach ([
        'MODIFY control_id VARCHAR(64) NOT NULL',
        'MODIFY domain VARCHAR(128) NOT NULL DEFAULT \'\'',
    ] as $modifySql) {
        try {
            $db->exec('ALTER TABLE ce_control_library ' . $modifySql);
        } catch (Throwable $e) {
            // Keep migration idempotent when column already widened.
        }
    }

    // Legacy column backfills — wrap each in try/catch so render-safe mode
    // (which unconditionally reports columns as existing) cannot cause a fatal.
    $backfills = [
        "UPDATE ce_control_library SET title = name WHERE title IS NULL OR title = ''" => 'name',
        "UPDATE ce_control_library SET tags = categories WHERE (tags IS NULL OR tags = '[]') AND categories IS NOT NULL" => 'categories',
        "UPDATE ce_control_library SET category = type WHERE category IS NULL OR category = ''" => 'type',
        "UPDATE ce_control_library SET control_class = category WHERE (control_class IS NULL OR control_class = '') AND category IS NOT NULL" => 'control_class',
    ];
    foreach ($backfills as $sql => $legacyCol) {
        try {
            if (field_exists_in_table($legacyCol, 'ce_control_library')) {
                $db->exec($sql);
            }
        } catch (Throwable $e) {
            // Column may not actually exist (render-safe mode false positive).
        }
    }
    if (field_exists_in_table('domain', 'ce_control_library')) {
        try {
            $db->exec("UPDATE ce_control_library SET domain = CASE
                WHEN domain = 'A.5' THEN 'Organizational Controls'
                WHEN domain = 'A.6' THEN 'People Controls'
                WHEN domain = 'A.7' THEN 'Physical Controls'
                WHEN domain = 'A.8' THEN 'Technological Controls'
                WHEN domain REGEXP '^A\\.[0-9]+$' THEN CONCAT('ISO Domain ', domain)
                ELSE domain END");
        } catch (Throwable $e) {
            // Column may not actually exist (render-safe mode false positive).
        }
    }
    try {
        if (field_exists_in_table('affects_I', 'ce_control_library')) {
            $db->exec("UPDATE ce_control_library SET
                confidentiality_impact = CASE WHEN affects_I = 1 THEN 'high' ELSE 'low' END,
                integrity_impact = CASE WHEN affects_I = 1 THEN 'high' ELSE 'medium' END,
                availability_impact = CASE WHEN affects_L = 1 THEN 'medium' ELSE 'low' END");
        }
    } catch (Throwable $e) {
        // Column may not actually exist (render-safe mode false positive).
    }
    $db->exec("UPDATE ce_control_library SET framework = 'ISO 27001' WHERE framework IS NULL OR framework = ''");
    $db->exec("UPDATE ce_control_library SET control_id = CONCAT('ISO27001-', control_id)
        WHERE control_id REGEXP '^A\\.[0-9]' AND control_id NOT LIKE 'ISO27001-%'");

    $drops = ['base_CE_L', 'base_CE_I', 'affects_L', 'affects_I', 'name', 'type', 'categories'];
    foreach ($drops as $col) {
        if (field_exists_in_table($col, 'ce_control_library')) {
            try {
                $db->exec('ALTER TABLE ce_control_library DROP COLUMN `' . $col . '`');
            } catch (Throwable $e) {
                // ignore
            }
        }
    }

    if (field_exists_in_table('title', 'ce_control_library')) {
        try {
            $db->exec('ALTER TABLE ce_control_library MODIFY title VARCHAR(255) NOT NULL');
        } catch (Throwable $e) {
            // ignore
        }
    }

    ce_control_library_ensure_metadata_schema_columns($db);

    db_close($db);
    $done = true;

    return true;
}

/**
 * @return array<int, string>
 */
function ce_control_library_framework_options(): array
{
    if (!function_exists('get_frameworks')) {
        require_once realpath(__DIR__ . '/governance.php');
    }
    if (!function_exists('get_frameworks')) {
        return ['ISO 27001', 'NIST CSF', 'CIS Controls'];
    }

    $options = [];
    foreach (get_frameworks(1) as $fw) {
        $name = trim((string) ($fw['name'] ?? ''));
        if ($name !== '') {
            $options[] = $name;
        }
    }

    return $options !== [] ? array_values(array_unique($options)) : ['ISO 27001'];
}

/**
 * Control Class names from admin Configure (add_remove_values.php → control_class table).
 *
 * @return array<int, string>
 */
function ce_control_library_admin_control_class_names(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $names = [];
    if (function_exists('table_exists') && table_exists('control_class')) {
        if (!function_exists('get_table')) {
            require_once realpath(__DIR__ . '/functions.php');
        }
        foreach (get_table('control_class') as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name !== '' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
    }

    $cache = $names;

    return $cache;
}

/**
 * Governance source-of-truth map:
 *   domain (Control Class from admin) => control classes for that domain.
 *
 * Admin Control Class values are 1:1 (domain name = control_class name).
 * Legacy rows in ce_control_library keep their stored domain/class pairs.
 *
 * @return array<string, array<int, string>>
 */
/**
 * CASE-01 (DEC-CM01-04): Explicit Enterprise Control entity boundary predicate.
 * Never infers entity type from code prefixes, names, or labels.
 */
function ce_control_library_enterprise_filter_sql(PDO $db, string $alias = ''): string
{
    static $hasCol = null;
    if ($hasCol === null) {
        try {
            $hasCol = (int) $db->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'ce_control_library'
                   AND COLUMN_NAME = 'control_entity_type'"
            )->fetchColumn() === 1;
        } catch (Throwable $e) {
            $hasCol = false;
        }
    }
    if (!$hasCol) {
        return '';
    }
    $prefix = $alias !== '' ? ($alias . '.') : '';
    return " AND {$prefix}control_entity_type = 'ENTERPRISE_CONTROL'";
}

function ce_control_library_governance_domain_class_map(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $map = [];
    foreach (ce_control_library_admin_control_class_names() as $class_name) {
        $map[$class_name] = [$class_name];
    }

    if (table_exists('ce_control_library')) {
        $db = db_open();
        $has_control_class = function_exists('field_exists_in_table') && field_exists_in_table('control_class', 'ce_control_library');
        $control_class_expr = $has_control_class
            ? "COALESCE(NULLIF(control_class, ''), NULLIF(category, ''))"
            : "NULLIF(category, '')";
        $entSql = ce_control_library_enterprise_filter_sql($db);
        $stmt = $db->prepare("
            SELECT DISTINCT domain, {$control_class_expr} AS control_class
            FROM ce_control_library
            WHERE domain IS NOT NULL AND domain != ''{$entSql}
            ORDER BY domain, control_class
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        foreach ($rows as $row) {
            $domain = trim((string) ($row['domain'] ?? ''));
            $control_class = trim((string) ($row['control_class'] ?? ''));
            if ($domain === '' || $control_class === '') {
                continue;
            }
            if (!isset($map[$domain])) {
                $map[$domain] = [];
            }
            if (!in_array($control_class, $map[$domain], true)) {
                $map[$domain][] = $control_class;
            }
        }
    }

    ksort($map);

    $cache = $map;

    return $cache;
}

/**
 * @return array<int, array{id:int,name:string,category:string}>
 */
function ce_control_library_threat_catalog_options(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    if (!function_exists('get_threat_catalogs')) {
        require_once realpath(__DIR__ . '/functions.php');
    }

    $rows = function_exists('get_threat_catalogs') ? get_threat_catalogs() : [];
    $result = [];
    foreach ((array) $rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $result[] = [
            'id' => $id,
            'name' => (string) ($row['name'] ?? ''),
            'category' => (string) ($row['group_name'] ?? ''),
        ];
    }

    $cache = $result;

    return $cache;
}

/**
 * @param array<int|string, mixed> $raw_ids
 * @return int[]
 */
function ce_control_library_normalize_threat_ids(array $raw_ids): array
{
    $valid_ids = [];
    foreach (ce_control_library_threat_catalog_options() as $threat) {
        $valid_ids[(int) $threat['id']] = true;
    }

    $ids = [];
    foreach ($raw_ids as $raw) {
        $id = (int) $raw;
        if ($id > 0 && isset($valid_ids[$id]) && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }

    sort($ids);

    return $ids;
}

function ce_control_library_validate_framework(string $framework): bool
{
    $framework = trim($framework);
    if ($framework === '') {
        return false;
    }

    $options = ce_control_library_framework_options();
    if (in_array($framework, $options, true)) {
        return true;
    }

    $aliases = ce_control_library_framework_filter_values($framework) ?? [];
    foreach ($aliases as $candidate) {
        if (in_array($candidate, $options, true)) {
            return true;
        }
    }

    if (in_array($framework, $aliases, true)) {
        return true;
    }

    if (table_exists('ce_control_library')) {
        $db = db_open();
        $entSql = ce_control_library_enterprise_filter_sql($db);
        $stmt = $db->prepare('SELECT 1 FROM ce_control_library WHERE framework = :fw' . $entSql . ' LIMIT 1');
        $stmt->execute([':fw' => $framework]);
        $exists = (bool) $stmt->fetchColumn();
        db_close($db);

        return $exists;
    }

    return false;
}

function ce_control_library_validate_domain_control_class(string $domain, string $control_class): bool
{
    $domain = trim($domain);
    $control_class = trim($control_class);
    if ($domain === '' || $control_class === '') {
        return false;
    }

    $map = ce_control_library_governance_domain_class_map();
    if (!isset($map[$domain])) {
        return false;
    }

    return in_array($control_class, $map[$domain], true);
}

function ce_control_library_validate_enum(string $value, array $allowed): bool
{
    return in_array(strtolower(trim($value)), $allowed, true);
}

function ce_control_library_validate_optional_enum(?string $value, array $allowed): bool
{
    $value = strtolower(trim((string) $value));
    if ($value === '') {
        return true;
    }

    return in_array($value, $allowed, true);
}

/**
 * @param array<string, mixed> $data
 */
function ce_control_library_optional_enum_from_input(string $key, array $allowed, array $data): ?string
{
    $value = strtolower(trim((string) ($data[$key] ?? '')));
    if ($value === '') {
        return null;
    }

    return in_array($value, $allowed, true) ? $value : $value;
}

/**
 * Add missing metadata columns and ensure classification enums allow NULL (no auto-defaults).
 */
function ce_control_library_ensure_metadata_schema_columns(PDO $db): void
{
    static $done = false;
    if ($done || !function_exists('field_exists_in_table')) {
        return;
    }

    $adds = [
        'control_class' => "ADD COLUMN control_class VARCHAR(255) NULL AFTER domain",
        'control_type' => "ADD COLUMN control_type ENUM('preventive','detective','corrective') NULL DEFAULT NULL",
        'csf_function' => "ADD COLUMN csf_function ENUM('identify','protect','detect','respond','recover') NULL DEFAULT NULL",
        'operational_capability' => "ADD COLUMN operational_capability ENUM('governance','asset_management','protection','defense','resilience') NULL DEFAULT NULL",
        'security_domain' => "ADD COLUMN security_domain ENUM('governance_ecosystem','protection','defense','resilience') NULL DEFAULT NULL",
        'threat_ids' => 'ADD COLUMN threat_ids JSON NULL',
        'ai_context' => 'ADD COLUMN ai_context TEXT NULL',
    ];

    foreach ($adds as $col => $sql) {
        if (field_exists_in_table($col, 'ce_control_library')) {
            continue;
        }
        try {
            $db->exec('ALTER TABLE ce_control_library ' . $sql);
        } catch (Throwable $e) {
            // Column may already exist under different detection timing.
        }
    }

    ce_control_library_reset_schema_cache();

    $mods = [
        "MODIFY control_type ENUM('preventive','detective','corrective') NULL DEFAULT NULL",
        "MODIFY csf_function ENUM('identify','protect','detect','respond','recover') NULL DEFAULT NULL",
        "MODIFY operational_capability ENUM('governance','asset_management','protection','defense','resilience') NULL DEFAULT NULL",
        "MODIFY security_domain ENUM('governance_ecosystem','protection','defense','resilience') NULL DEFAULT NULL",
    ];

    foreach ($mods as $sql) {
        if (!field_exists_in_table(explode(' ', $sql)[1], 'ce_control_library')) {
            continue;
        }
        try {
            $db->exec('ALTER TABLE ce_control_library ' . $sql);
        } catch (Throwable $e) {
            // Column may already be nullable or DDL unsupported in this pass.
        }
    }

    ce_control_library_reset_schema_cache();

    $done = true;
}

function ce_control_library_reset_schema_cache(): void
{
    if (function_exists('ce_schema_cache_reset')) {
        ce_schema_cache_reset();
    }
}

function ce_control_library_clear_query_cache(): void
{
    $GLOBALS['ce_control_library_query_cache'] = [];
    ce_control_library_clear_translation_cache();
}

/**
 * @param mixed $input
 * @return array<int, string>
 */
function ce_control_library_parse_list_field($input): array
{
    if (is_array($input)) {
        return array_values(array_filter(array_map(static fn ($v) => trim((string) $v), $input)));
    }

    $raw = trim((string) $input);
    if ($raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        return array_values(array_filter(array_map(static fn ($v) => trim((string) $v), $decoded)));
    }

    return array_values(array_filter(array_map('trim', explode(',', $raw))));
}

/**
 * @param mixed $value
 */
function ce_control_library_encode_json_field($value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    if (is_string($value) && str_starts_with(trim($value), '[')) {
        $decoded = json_decode($value, true);

        return is_array($decoded)
            ? json_encode(array_values($decoded), JSON_UNESCAPED_UNICODE)
            : json_encode(ce_control_library_parse_list_field($value), JSON_UNESCAPED_UNICODE);
    }
    if (is_array($value)) {
        return json_encode(array_values($value), JSON_UNESCAPED_UNICODE);
    }

    return json_encode(ce_control_library_parse_list_field($value), JSON_UNESCAPED_UNICODE);
}

/**
 * @param mixed $raw
 * @return array<int, string>
 */
function ce_control_library_decode_json_field($raw): array
{
    if (is_array($raw)) {
        return array_values(array_map('strval', $raw));
    }
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);

    return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function ce_control_library_normalize_row(array $row): array
{
    $threat_ids = ce_control_library_decode_json_field($row['threat_ids'] ?? []);
    $threat_ids = array_values(array_map('intval', $threat_ids));
    $threat_map = [];
    foreach (ce_control_library_threat_catalog_options() as $threat) {
        $threat_map[(int) $threat['id']] = $threat;
    }
    $threats = [];
    foreach ($threat_ids as $tid) {
        if (isset($threat_map[$tid])) {
            $threats[] = [
                'id' => (int) $threat_map[$tid]['id'],
                'name' => (string) $threat_map[$tid]['name'],
            ];
        }
    }

    return [
        'id' => (int) ($row['id'] ?? 0),
        'control_id' => (string) ($row['control_id'] ?? ''),
        'title' => (string) ($row['title'] ?? $row['name'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
        'framework' => (string) ($row['framework'] ?? 'ISO 27001'),
        'domain' => (string) ($row['domain'] ?? ''),
        'control_class' => (string) ($row['control_class'] ?? $row['category'] ?? ''),
        'control_type' => (string) ($row['control_type'] ?? ''),
        'csf_function' => (string) ($row['csf_function'] ?? ''),
        'operational_capability' => (string) ($row['operational_capability'] ?? ''),
        'security_domain' => (string) ($row['security_domain'] ?? ''),
        'category' => (string) ($row['category'] ?? ''),
        'cia' => [
            'C' => (string) ($row['confidentiality_impact'] ?? 'medium'),
            'I' => (string) ($row['integrity_impact'] ?? 'medium'),
            'A' => (string) ($row['availability_impact'] ?? 'medium'),
        ],
        'confidentiality_impact' => (string) ($row['confidentiality_impact'] ?? 'medium'),
        'integrity_impact' => (string) ($row['integrity_impact'] ?? 'medium'),
        'availability_impact' => (string) ($row['availability_impact'] ?? 'medium'),
        'tags' => ce_control_library_decode_json_field($row['tags'] ?? $row['categories'] ?? []),
        'threat_ids' => $threat_ids,
        'threats' => $threats,
        'use_cases' => (string) ($row['use_cases'] ?? ''),
        'implementation_guidance' => (string) ($row['implementation_guidance'] ?? ''),
        'ai_summary' => (string) ($row['ai_summary'] ?? ''),
        'ai_context' => (string) ($row['ai_context'] ?? ''),
        'ai_keywords' => ce_control_library_decode_json_field($row['ai_keywords'] ?? []),
        'status' => (string) ($row['status'] ?? 'active'),
        'is_custom' => !empty($row['is_custom']),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        // Back-compat aliases for legacy consumers.
        'name' => (string) ($row['title'] ?? $row['name'] ?? ''),
    ];
}

/**
 * Normalize / expand framework filter values (ISO catalog aliases).
 *
 * @return array<int, string>|null null = no framework filter
 */
function ce_control_library_framework_filter_values(?string $framework): ?array
{
    if ($framework === null || trim($framework) === '') {
        return null;
    }

    $framework = trim($framework);
    $values = [$framework];

    $is_iso = stripos($framework, 'ISO') !== false || stripos($framework, '27001') !== false;
    if ($is_iso) {
        $values = array_merge($values, [
            'ISO 27001',
            'ISO/IEC 27001:2022',
            'ISO/IEC 27001',
            'ISO27001',
        ]);
    }

    if (table_exists('ce_control_library')) {
        $db = db_open();
        $like = $is_iso ? '%ISO%' : '%' . $framework . '%';
        $entSql = ce_control_library_enterprise_filter_sql($db);
        $stmt = $db->prepare('SELECT DISTINCT framework FROM ce_control_library WHERE framework LIKE :like' . $entSql);
        $stmt->execute([':like' => $like]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $row_fw) {
            $row_fw = trim((string) $row_fw);
            if ($row_fw !== '') {
                $values[] = $row_fw;
            }
        }
        db_close($db);
    }

    return array_values(array_unique($values));
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_control_library_filter_rows_by_framework(array $rows, ?string $framework): array
{
    $framework_values = ce_control_library_framework_filter_values($framework);
    if ($framework_values === null) {
        return $rows;
    }

    return array_values(array_filter($rows, static function (array $row) use ($framework_values): bool {
        $row_fw = trim((string) ($row['framework'] ?? ''));

        return $row_fw !== '' && in_array($row_fw, $framework_values, true);
    }));
}

/**
 * Admin/governance listing.
 *
 * @return array<int, array<string, mixed>>
 */
function get_control_library(?string $framework = null, ?string $domain = null, ?string $status = 'active', ?string $search = null, ?string $lang = null): array
{
    ce_control_library_migrate_schema_if_needed();

    if (!function_exists('table_exists') || !table_exists('ce_control_library')) {
        return [];
    }

    $resolved_lang = ce_control_library_resolve_lang($lang);
    $cache_key = implode('|', [
        (string) $framework,
        (string) $domain,
        (string) $status,
        (string) $search,
        $resolved_lang,
    ]);
    if (!isset($GLOBALS['ce_control_library_query_cache']) || !is_array($GLOBALS['ce_control_library_query_cache'])) {
        $GLOBALS['ce_control_library_query_cache'] = [];
    }
    if (array_key_exists($cache_key, $GLOBALS['ce_control_library_query_cache'])) {
        return $GLOBALS['ce_control_library_query_cache'][$cache_key];
    }

    $db = db_open();
    $sql = 'SELECT * FROM ce_control_library WHERE 1=1' . ce_control_library_enterprise_filter_sql($db);
    $params = [];
    if ($status !== null && $status !== '') {
        $sql .= ' AND status = :status';
        $params[':status'] = $status;
    }
    $framework_values = ce_control_library_framework_filter_values($framework);
    if ($framework_values !== null && $framework_values !== []) {
        if (count($framework_values) === 1) {
            $sql .= ' AND framework = :framework';
            $params[':framework'] = $framework_values[0];
        } else {
            $placeholders = [];
            foreach ($framework_values as $idx => $fw_val) {
                $key = ':framework_' . $idx;
                $placeholders[] = $key;
                $params[$key] = $fw_val;
            }
            $sql .= ' AND framework IN (' . implode(', ', $placeholders) . ')';
        }
    }
    if ($domain !== null && $domain !== '') {
        $sql .= ' AND domain = :domain';
        $params[':domain'] = $domain;
    }
    if ($search !== null && trim($search) !== '') {
        $sql .= ' AND (title LIKE :search OR control_id LIKE :search)';
        $params[':search'] = '%' . trim($search) . '%';
    }
    $sql .= ' ORDER BY framework ASC, control_id ASC';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $normalized = array_map('ce_control_library_normalize_row', $rows);
    $normalized = ce_control_library_apply_translations_to_rows($normalized, $resolved_lang);
    $GLOBALS['ce_control_library_query_cache'][$cache_key] = $normalized;

    return $normalized;
}

/**
 * Single source of truth for recommendation + AI engines (DB-driven, risk-context matched).
 * Does not fall back to static control libraries.
 *
 * @param array<string, mixed> $options limit, min_score, framework, status
 * @return array<int, array<string, mixed>>
 */
function ce_get_control_library(int $risk_id, array $options = []): array
{
    if ($risk_id <= 0) {
        return [];
    }

    // Re-entrancy guard: scoring / assistant paths must not recurse into recommendations.
    if (!empty($GLOBALS['ce_get_control_library_busy'])) {
        return [];
    }
    $GLOBALS['ce_get_control_library_busy'] = true;

    try {
        ce_control_library_migrate_schema_if_needed();

        $limit = max(1, min(100, (int) ($options['library_limit'] ?? $options['limit'] ?? CE_CONTROL_LIBRARY_DEFAULT_LIMIT)));
        $min_score = (float) ($options['min_score'] ?? 0.0);
        $framework_filter = isset($options['framework']) ? (string) $options['framework'] : null;
        $status = array_key_exists('status', $options) ? $options['status'] : 'active';
        $status = $status === null ? null : (string) $status;
        $ui_lang = ce_control_library_resolve_lang(isset($options['lang']) ? (string) $options['lang'] : null);

        $risk = ce_control_library_build_recommendation_risk($risk_id);
        $catalog = get_control_library($framework_filter, null, $status, null, $ui_lang);

        $scored = [];
        foreach ($catalog as $control) {
            $match = ce_control_library_score_control($control, $risk);
            if ($match['score'] < $min_score) {
                continue;
            }
            $control['score'] = $match['score'];
            $control['match_score'] = $match['score'];
            $control['explanation'] = $match['explanation'];
            $scored[] = $control;
        }

        usort($scored, static fn (array $a, array $b) => ($b['score'] <=> $a['score'])
            ?: strcmp((string) ($a['control_id'] ?? ''), (string) ($b['control_id'] ?? '')));

        return array_slice($scored, 0, $limit);
    } catch (Throwable $e) {
        if (function_exists('write_debug_log')) {
            write_debug_log('ce_get_control_library failed: ' . $e->getMessage());
        }

        return [];
    } finally {
        $GLOBALS['ce_get_control_library_busy'] = false;
    }
}

/**
 * Normalized risk input for recommendation matching.
 *
 * @return array{
 *   threat_ids: int[],
 *   cia: array{C:string,I:string,A:string},
 *   domain: string,
 *   control_class: string,
 *   keywords: array<int, string>,
 *   id: int
 * }
 */
function ce_control_library_build_recommendation_risk(int $risk_id): array
{
    $context = ce_control_library_resolve_risk_context($risk_id);
    $cia = ce_control_library_risk_cia_levels($context);
    $domain = trim((string) ($context['domain'] ?? $context['risk_domain'] ?? ''));
    if ($domain === '') {
        $category_raw = $context['category'] ?? '';
        if (is_numeric($category_raw) && function_exists('get_name_by_value')) {
            $domain = trim((string) get_name_by_value('category', (int) $category_raw));
        } else {
            $domain = trim((string) $category_raw);
        }
    }
    $control_class = trim((string) ($context['control_class'] ?? $context['risk_control_class'] ?? ''));
    if ($control_class === '' && $domain !== '') {
        $admin_classes = ce_control_library_admin_control_class_names();
        if (in_array($domain, $admin_classes, true)) {
            $control_class = $domain;
        }
    }

    return [
        'id' => $risk_id,
        'threat_ids' => ce_control_library_extract_risk_threat_ids($context),
        'cia' => $cia,
        'domain' => $domain,
        'control_class' => $control_class,
        'keywords' => ce_control_library_extract_risk_keywords($context),
    ];
}

/**
 * Score one library control against a normalized risk context.
 *
 * @param array<string, mixed> $control
 * @param array<string, mixed> $risk
 * @return array{score: float, explanation: array<string, mixed>}
 */
function ce_control_library_score_control(array $control, array $risk): array
{
    $score = 0.0;
    $risk_threat_ids = array_values(array_map('intval', (array) ($risk['threat_ids'] ?? [])));
    $control_threat_ids = array_values(array_map('intval', (array) ($control['threat_ids'] ?? [])));
    $matched_threat_ids = array_values(array_intersect($risk_threat_ids, $control_threat_ids));
    $score += count($matched_threat_ids) * 50.0;

    $matched_threat_names = [];
    foreach ((array) ($control['threats'] ?? []) as $threat) {
        if (!is_array($threat)) {
            continue;
        }
        $tid = (int) ($threat['id'] ?? 0);
        if ($tid > 0 && in_array($tid, $matched_threat_ids, true)) {
            $matched_threat_names[] = (string) ($threat['name'] ?? ('#' . $tid));
        }
    }

    $risk_cia = (array) ($risk['cia'] ?? []);
    $control_cia = (array) ($control['cia'] ?? []);
    $cia_match = [];
    foreach (['C' => 'Confidentiality', 'I' => 'Integrity', 'A' => 'Availability'] as $axis => $label) {
        $risk_level = strtolower((string) ($risk_cia[$axis] ?? ''));
        $ctrl_level = strtolower((string) ($control_cia[$axis] ?? ($control[
            $axis === 'C' ? 'confidentiality_impact' : ($axis === 'I' ? 'integrity_impact' : 'availability_impact')
        ] ?? '')));
        if ($risk_level !== '' && $risk_level === $ctrl_level) {
            $score += 15.0;
            $cia_match[$axis] = [
                'axis' => $label,
                'level' => $risk_level,
                'matched' => true,
            ];
        } else {
            $cia_match[$axis] = [
                'axis' => $label,
                'level' => $risk_level,
                'control_level' => $ctrl_level,
                'matched' => false,
            ];
        }
    }

    $risk_domain = trim((string) ($risk['domain'] ?? ''));
    $control_domain = trim((string) ($control['domain'] ?? ''));
    $domain_match = $risk_domain !== '' && strcasecmp($risk_domain, $control_domain) === 0;
    if ($domain_match) {
        $score += 20.0;
    }

    $risk_class = trim((string) ($risk['control_class'] ?? ''));
    $control_class = trim((string) ($control['control_class'] ?? ''));
    $class_match = $risk_class !== '' && strcasecmp($risk_class, $control_class) === 0;
    if ($class_match) {
        $score += 25.0;
    }

    $keywords = array_map('strtolower', array_map('strval', (array) ($risk['keywords'] ?? [])));
    $tags = array_map('strtolower', array_map('strval', (array) ($control['tags'] ?? [])));
    $tag_matches = array_values(array_intersect($keywords, $tags));
    $score += count($tag_matches) * 5.0;

    $explanation = [
        'matched_threats' => $matched_threat_names !== [] ? $matched_threat_names : $matched_threat_ids,
        'matched_threat_ids' => $matched_threat_ids,
        'cia_match' => $cia_match,
        'domain_match' => $domain_match,
        'control_class_match' => $class_match,
        'tag_matches' => $tag_matches,
        'score' => round($score, 2),
        'summary' => ce_control_library_explanation_summary([
            'matched_threats' => $matched_threat_names !== [] ? $matched_threat_names : $matched_threat_ids,
            'cia_match' => $cia_match,
            'domain_match' => $domain_match,
            'domain' => $control_domain,
            'control_class_match' => $class_match,
            'control_class' => $control_class,
            'score' => round($score, 2),
        ]),
    ];

    return [
        'score' => round($score, 2),
        'explanation' => $explanation,
    ];
}

/**
 * @param array<string, mixed> $parts
 * @return array<int, string>
 */
function ce_control_library_explanation_summary(array $parts): array
{
    $lines = [];
    $matched = (array) ($parts['matched_threats'] ?? []);
    if ($matched !== []) {
        $lines[] = 'Matched ' . count($matched) . ' threat' . (count($matched) === 1 ? '' : 's');
    }
    foreach ((array) ($parts['cia_match'] ?? []) as $axis_info) {
        if (!is_array($axis_info) || empty($axis_info['matched'])) {
            continue;
        }
        $axis = (string) ($axis_info['axis'] ?? '');
        $level = ucfirst((string) ($axis_info['level'] ?? ''));
        if ($axis !== '' && $level !== '') {
            $lines[] = 'Aligned with ' . $axis . ': ' . $level;
        }
    }
    if (!empty($parts['domain_match'])) {
        $domain = trim((string) ($parts['domain'] ?? ''));
        $lines[] = $domain !== '' ? ('Same domain: ' . $domain) : 'Same domain';
    }
    if (!empty($parts['control_class_match'])) {
        $class = trim((string) ($parts['control_class'] ?? ''));
        $lines[] = $class !== '' ? ('Same control class: ' . $class) : 'Same control class';
    }
    if ($lines === [] && isset($parts['score'])) {
        $lines[] = 'Score: ' . (string) $parts['score'];
    }

    return $lines;
}

/**
 * Compact AI payload from top recommended controls.
 *
 * @param array<int, array<string, mixed>> $top_controls
 * @return array<int, array{title: string, summary: string, threats: array<int, mixed>}>
 */
function ce_control_library_ai_input_from_top(array $top_controls): array
{
    return array_values(array_map(static function (array $c): array {
        return [
            'title' => (string) ($c['title_en'] ?? $c['title'] ?? $c['name'] ?? ''),
            'summary' => (string) ($c['ai_summary_en'] ?? $c['ai_summary'] ?? ''),
            'description' => (string) ($c['description_en'] ?? $c['description'] ?? ''),
            'threats' => (array) ($c['threats'] ?? $c['threat_ids'] ?? []),
            'control_id' => (string) ($c['control_id'] ?? ''),
            'score' => (float) ($c['score'] ?? $c['match_score'] ?? 0),
            'explanation' => (array) ($c['explanation'] ?? []),
        ];
    }, $top_controls));
}

/**
 * @return array<string, mixed>|null
 */
function get_control_library_by_ref(string $control_ref, ?string $lang = null): ?array
{
    ce_control_library_migrate_schema_if_needed();

    if (!table_exists('ce_control_library')) {
        return null;
    }

    $db = db_open();
    $entSql = ce_control_library_enterprise_filter_sql($db);
    $stmt = $db->prepare('SELECT * FROM ce_control_library WHERE control_id = :cid' . $entSql . ' LIMIT 1');
    $stmt->execute([':cid' => $control_ref]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return null;
    }

    $normalized = ce_control_library_normalize_row($row);
    $localized = ce_control_library_apply_translations_to_rows([$normalized], $lang);

    return $localized[0] ?? $normalized;
}

/**
 * @param array<string, mixed> $data
 */
function ce_control_library_sanitize_input(array $data): array
{
    $cia = static function (string $key) use ($data): string {
        $v = strtolower(trim((string) ($data[$key] ?? 'medium')));

        return in_array($v, ['low', 'medium', 'high'], true) ? $v : 'medium';
    };
    $threat_raw = $data['threat_ids'] ?? ($data['threats'] ?? []);
    if (!is_array($threat_raw)) {
        $threat_raw = ce_control_library_parse_list_field($threat_raw);
    }
    $threat_ids = ce_control_library_normalize_threat_ids((array) $threat_raw);

    $control_type = ce_control_library_optional_enum_from_input(
        'control_type',
        ce_control_library_lookup_allowed(CE_CONTROL_LIBRARY_LOOKUP_CLASS, CE_CONTROL_TYPES),
        $data
    );
    $csf_function = ce_control_library_optional_enum_from_input(
        'csf_function',
        ce_control_library_lookup_allowed(CE_CONTROL_LIBRARY_LOOKUP_CSF, CE_CSF_FUNCTIONS),
        $data
    );
    $operational_capability = ce_control_library_optional_enum_from_input(
        'operational_capability',
        ce_control_library_lookup_allowed(CE_CONTROL_LIBRARY_LOOKUP_OPERATIONAL, CE_OPERATIONAL_CAPABILITIES),
        $data
    );
    $security_domain = ce_control_library_optional_enum_from_input(
        'security_domain',
        ce_control_library_lookup_allowed(CE_CONTROL_LIBRARY_LOOKUP_SECURITY_DOMAIN, CE_SECURITY_DOMAINS),
        $data
    );

    $normalized = [
        'control_id' => trim((string) ($data['control_id'] ?? '')),
        'title' => trim((string) ($data['title'] ?? $data['name'] ?? '')),
        'description' => trim((string) ($data['description'] ?? '')),
        'framework' => trim((string) ($data['framework'] ?? 'ISO 27001')),
        'domain' => trim((string) ($data['domain'] ?? '')),
        'control_class' => trim((string) ($data['control_class'] ?? $data['category'] ?? '')),
        'control_type' => $control_type,
        'csf_function' => $csf_function,
        'operational_capability' => $operational_capability,
        'security_domain' => $security_domain,
        'category' => trim((string) ($data['category'] ?? '')),
        'confidentiality_impact' => $cia('confidentiality_impact'),
        'integrity_impact' => $cia('integrity_impact'),
        'availability_impact' => $cia('availability_impact'),
        'tags' => ce_control_library_parse_list_field($data['tags'] ?? $data['categories'] ?? ''),
        'threat_ids' => $threat_ids,
        'use_cases' => trim((string) ($data['use_cases'] ?? '')),
        'implementation_guidance' => trim((string) ($data['implementation_guidance'] ?? '')),
        'ai_summary' => trim((string) ($data['ai_summary'] ?? '')),
        'ai_context' => trim((string) ($data['ai_context'] ?? '')),
        'ai_keywords' => ce_control_library_parse_list_field($data['ai_keywords'] ?? ''),
        'status' => (($data['status'] ?? 'active') === 'inactive') ? 'inactive' : 'active',
        'is_custom' => !empty($data['is_custom']),
    ];

    return $normalized;
}

/**
 * @param array<string, mixed> $data
 * @return array{ok:bool, errors:array<int,string>, warnings:array<int,string>}
 */
function ce_control_library_validate_input(array $data, int $edit_id = 0): array
{
    $errors = [];
    $warnings = [];
    if (($data['control_id'] ?? '') === '') {
        $errors[] = 'control_id_required';
    }
    if (($data['title'] ?? '') === '') {
        $errors[] = 'title_required';
    }
    if ($edit_id <= 0 && ($data['description'] ?? '') === '') {
        $errors[] = 'description_required';
    }
    if (($data['framework'] ?? '') === '' || !ce_control_library_validate_framework((string) $data['framework'])) {
        $errors[] = 'invalid_framework';
    }
    if (($data['domain'] ?? '') === '' || ($data['control_class'] ?? '') === '') {
        $errors[] = 'domain_control_class_required';
    } elseif (!ce_control_library_validate_domain_control_class((string) $data['domain'], (string) $data['control_class'])) {
        $errors[] = 'invalid_domain_control_class';
    }
    if (!ce_control_library_validate_optional_enum(
        $data['control_type'] === null ? '' : (string) $data['control_type'],
        ce_control_library_lookup_allowed(CE_CONTROL_LIBRARY_LOOKUP_CLASS, CE_CONTROL_TYPES)
    )) {
        $errors[] = 'invalid_control_type';
    }
    if (!ce_control_library_validate_optional_enum(
        $data['csf_function'] === null ? '' : (string) $data['csf_function'],
        ce_control_library_lookup_allowed(CE_CONTROL_LIBRARY_LOOKUP_CSF, CE_CSF_FUNCTIONS)
    )) {
        $errors[] = 'invalid_csf_function';
    }
    if (!ce_control_library_validate_optional_enum(
        $data['operational_capability'] === null ? '' : (string) $data['operational_capability'],
        ce_control_library_lookup_allowed(CE_CONTROL_LIBRARY_LOOKUP_OPERATIONAL, CE_OPERATIONAL_CAPABILITIES)
    )) {
        $errors[] = 'invalid_operational_capability';
    }
    if (!ce_control_library_validate_optional_enum(
        $data['security_domain'] === null ? '' : (string) $data['security_domain'],
        ce_control_library_lookup_allowed(CE_CONTROL_LIBRARY_LOOKUP_SECURITY_DOMAIN, CE_SECURITY_DOMAINS)
    )) {
        $errors[] = 'invalid_security_domain';
    }
    $category_allowed = array_map(
        static fn ($v) => strtolower(trim((string) $v)),
        ce_control_library_category_type_options()
    );
    $category_val = strtolower(trim((string) ($data['category'] ?? '')));
    if ($category_val !== '' && !in_array($category_val, $category_allowed, true)) {
        if ($edit_id <= 0) {
            $errors[] = 'invalid_category';
        }
    }
    $cia_allowed = ce_control_library_lookup_allowed(CE_CONTROL_LIBRARY_LOOKUP_PROTECTION, CE_PROTECTION_LEVELS);
    foreach (['confidentiality_impact', 'integrity_impact', 'availability_impact'] as $cia_key) {
        if (!in_array(strtolower((string) ($data[$cia_key] ?? '')), $cia_allowed, true)) {
            $errors[] = 'invalid_' . $cia_key;
        }
    }

    // Consistency warnings (do not block save)
    if (($data['control_type'] ?? '') === 'preventive' && ($data['csf_function'] ?? '') === 'detect') {
        $warnings[] = 'warning_preventive_detect_mismatch';
    }
    if (($data['csf_function'] ?? '') === 'recover' && ($data['operational_capability'] ?? '') !== 'resilience') {
        $warnings[] = 'warning_recover_requires_resilience';
    }

    $input_threat_ids = array_values(array_unique(array_map('intval', (array) ($data['threat_ids'] ?? []))));
    $normalized_threat_ids = ce_control_library_normalize_threat_ids($input_threat_ids);
    if (count($input_threat_ids) !== count($normalized_threat_ids)) {
        $errors[] = 'invalid_threat_ids';
    }

    if (($data['control_id'] ?? '') !== '' && table_exists('ce_control_library')) {
        $db = db_open();
        $sql = 'SELECT id FROM ce_control_library WHERE control_id = :cid';
        if ($edit_id > 0) {
            $sql .= ' AND id != :id';
        }
        $stmt = $db->prepare($sql . ' LIMIT 1');
        $stmt->bindValue(':cid', (string) $data['control_id']);
        if ($edit_id > 0) {
            $stmt->bindValue(':id', $edit_id, PDO::PARAM_INT);
        }
        $stmt->execute();
        $dup = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);
        if ($dup) {
            $errors[] = 'duplicate_control_id';
        }
    }

    return ['ok' => $errors === [], 'errors' => $errors, 'warnings' => $warnings];
}

/**
 * @param array<string, mixed> $data
 */
function create_control(array $data): int
{
    ce_control_library_migrate_schema_if_needed();
    if (!table_exists('ce_control_library')) {
        return 0;
    }

    $data = ce_control_library_sanitize_input($data);
    $validation = ce_control_library_validate_input($data);
    if (!$validation['ok']) {
        return 0;
    }

    $db = db_open();
    $has_control_class = function_exists('field_exists_in_table') && field_exists_in_table('control_class', 'ce_control_library');
    $has_threat_ids = function_exists('field_exists_in_table') && field_exists_in_table('threat_ids', 'ce_control_library');
    $has_control_type = function_exists('field_exists_in_table') && field_exists_in_table('control_type', 'ce_control_library');
    $has_csf_function = function_exists('field_exists_in_table') && field_exists_in_table('csf_function', 'ce_control_library');
    $has_operational_capability = function_exists('field_exists_in_table') && field_exists_in_table('operational_capability', 'ce_control_library');
    $has_security_domain = function_exists('field_exists_in_table') && field_exists_in_table('security_domain', 'ce_control_library');
    $has_ai_context = function_exists('field_exists_in_table') && field_exists_in_table('ai_context', 'ce_control_library');

    $columns = [
        'control_id', 'title', 'description', 'framework', 'domain',
        'category', 'confidentiality_impact', 'integrity_impact', 'availability_impact',
        'tags', 'use_cases', 'implementation_guidance', 'ai_summary', 'ai_keywords',
        'status', 'is_custom',
    ];
    $values = [
        ':cid' => $data['control_id'],
        ':title' => $data['title'],
        ':description' => $data['description'],
        ':framework' => $data['framework'],
        ':domain' => $data['domain'],
        ':category' => $data['category'],
        ':c' => $data['confidentiality_impact'],
        ':i' => $data['integrity_impact'],
        ':a' => $data['availability_impact'],
        ':tags' => ce_control_library_encode_json_field($data['tags']),
        ':use_cases' => $data['use_cases'],
        ':guidance' => $data['implementation_guidance'],
        ':ai_summary' => $data['ai_summary'],
        ':ai_keywords' => ce_control_library_encode_json_field($data['ai_keywords']),
        ':status' => $data['status'],
        ':is_custom' => $data['is_custom'] ? 1 : 0,
    ];
    $placeholders = [
        ':cid', ':title', ':description', ':framework', ':domain',
        ':category', ':c', ':i', ':a',
        ':tags', ':use_cases', ':guidance', ':ai_summary', ':ai_keywords',
        ':status', ':is_custom',
    ];

    if ($has_control_class) {
        $columns[] = 'control_class';
        $placeholders[] = ':control_class';
        $values[':control_class'] = $data['control_class'];
    }
    if ($has_threat_ids) {
        $columns[] = 'threat_ids';
        $placeholders[] = ':threat_ids';
        $values[':threat_ids'] = ce_control_library_encode_json_field($data['threat_ids']);
    }
    if ($has_control_type) {
        $columns[] = 'control_type';
        $placeholders[] = ':control_type';
        $values[':control_type'] = $data['control_type'];
    }
    if ($has_csf_function) {
        $columns[] = 'csf_function';
        $placeholders[] = ':csf_function';
        $values[':csf_function'] = $data['csf_function'];
    }
    if ($has_operational_capability) {
        $columns[] = 'operational_capability';
        $placeholders[] = ':operational_capability';
        $values[':operational_capability'] = $data['operational_capability'];
    }
    if ($has_security_domain) {
        $columns[] = 'security_domain';
        $placeholders[] = ':security_domain';
        $values[':security_domain'] = $data['security_domain'];
    }
    if ($has_ai_context) {
        $columns[] = 'ai_context';
        $placeholders[] = ':ai_context';
        $values[':ai_context'] = $data['ai_context'];
    }

    $sql = 'INSERT INTO ce_control_library (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')';
    $stmt = $db->prepare($sql);
    $stmt->execute($values);
    $id = (int) $db->lastInsertId();
    db_close($db);
    ce_control_library_clear_query_cache();
    ce_control_library_persist_translations((string) $data['control_id'], $data);

    return $id;
}

/**
 * @param array<string, mixed> $data
 */
function update_control(int $id, array $data): bool
{
    ce_control_library_migrate_schema_if_needed();
    if ($id <= 0 || !table_exists('ce_control_library')) {
        return false;
    }

    $data = ce_control_library_sanitize_input($data);
    $validation = ce_control_library_validate_input($data, $id);
    if (!$validation['ok']) {
        return false;
    }

    $db = db_open();
    // GDR-07 + DEC-CM01-04: Canonical code immutability + Enterprise Control domain guard
    $entSql = ce_control_library_enterprise_filter_sql($db);
    $curStmt = $db->prepare('SELECT control_id FROM ce_control_library WHERE id = :id' . $entSql . ' LIMIT 1');
    $curStmt->execute([':id' => $id]);
    $existingControlCode = $curStmt->fetchColumn();
    if ($existingControlCode === false) {
        db_close($db);
        return false;
    }
    $existingControlCode = (string) $existingControlCode;
    $incomingCode = trim((string) ($data['control_id'] ?? ''));
    if ($incomingCode !== '' && $incomingCode !== $existingControlCode) {
        db_close($db);
        return false;
    }

    $has_control_class = function_exists('field_exists_in_table') && field_exists_in_table('control_class', 'ce_control_library');
    $has_threat_ids = function_exists('field_exists_in_table') && field_exists_in_table('threat_ids', 'ce_control_library');
    $has_control_type = function_exists('field_exists_in_table') && field_exists_in_table('control_type', 'ce_control_library');
    $has_csf_function = function_exists('field_exists_in_table') && field_exists_in_table('csf_function', 'ce_control_library');
    $has_operational_capability = function_exists('field_exists_in_table') && field_exists_in_table('operational_capability', 'ce_control_library');
    $has_security_domain = function_exists('field_exists_in_table') && field_exists_in_table('security_domain', 'ce_control_library');
    $has_ai_context = function_exists('field_exists_in_table') && field_exists_in_table('ai_context', 'ce_control_library');

    $sets = [
        'title = :title',
        'description = :description',
        'framework = :framework',
        'domain = :domain',
        'category = :category',
        'confidentiality_impact = :c',
        'integrity_impact = :i',
        'availability_impact = :a',
        'tags = :tags',
        'use_cases = :use_cases',
        'implementation_guidance = :guidance',
        'ai_summary = :ai_summary',
        'ai_keywords = :ai_keywords',
        'status = :status',
        'is_custom = :is_custom',
    ];
    if ($has_control_class) {
        $sets[] = 'control_class = :control_class';
    }
    if ($has_threat_ids) {
        $sets[] = 'threat_ids = :threat_ids';
    }
    if ($has_control_type) {
        $sets[] = 'control_type = :control_type';
    }
    if ($has_csf_function) {
        $sets[] = 'csf_function = :csf_function';
    }
    if ($has_operational_capability) {
        $sets[] = 'operational_capability = :operational_capability';
    }
    if ($has_security_domain) {
        $sets[] = 'security_domain = :security_domain';
    }
    if ($has_ai_context) {
        $sets[] = 'ai_context = :ai_context';
    }

    $values = [
        ':id' => $id,
        ':title' => $data['title'],
        ':description' => $data['description'],
        ':framework' => $data['framework'],
        ':domain' => $data['domain'],
        ':category' => $data['category'],
        ':c' => $data['confidentiality_impact'],
        ':i' => $data['integrity_impact'],
        ':a' => $data['availability_impact'],
        ':tags' => ce_control_library_encode_json_field($data['tags']),
        ':use_cases' => $data['use_cases'],
        ':guidance' => $data['implementation_guidance'],
        ':ai_summary' => $data['ai_summary'],
        ':ai_keywords' => ce_control_library_encode_json_field($data['ai_keywords']),
        ':status' => $data['status'],
        ':is_custom' => $data['is_custom'] ? 1 : 0,
    ];
    if ($has_control_class) {
        $values[':control_class'] = $data['control_class'];
    }
    if ($has_threat_ids) {
        $values[':threat_ids'] = ce_control_library_encode_json_field($data['threat_ids']);
    }
    if ($has_control_type) {
        $values[':control_type'] = $data['control_type'];
    }
    if ($has_csf_function) {
        $values[':csf_function'] = $data['csf_function'];
    }
    if ($has_operational_capability) {
        $values[':operational_capability'] = $data['operational_capability'];
    }
    if ($has_security_domain) {
        $values[':security_domain'] = $data['security_domain'];
    }
    if ($has_ai_context) {
        $values[':ai_context'] = $data['ai_context'];
    }

    $sql = 'UPDATE ce_control_library SET ' . implode(', ', $sets) . ' WHERE id = :id' . $entSql;
    $stmt = $db->prepare($sql);
    $ok = $stmt->execute($values);
    db_close($db);
    if ($ok) {
        ce_control_library_clear_query_cache();
        ce_control_library_persist_translations($existingControlCode, $data);
    }

    return (bool) $ok;
}

/**
 * Insert or update a control keyed by control_id.
 *
 * @param array<string, mixed> $data
 * @return array{ok:bool, action:string, id:int, errors:array<int,string>}
 */
function ce_control_library_upsert_control(array $data): array
{
    ce_control_library_migrate_schema_if_needed();
    if (!table_exists('ce_control_library')) {
        return ['ok' => false, 'action' => 'error', 'id' => 0, 'errors' => ['table_missing']];
    }

    $data = ce_control_library_sanitize_input($data);
    $existing = get_control_library_by_ref((string) $data['control_id']);
    $edit_id = $existing ? (int) ($existing['id'] ?? 0) : 0;
    $validation = ce_control_library_validate_input($data, $edit_id);
    if (!$validation['ok']) {
        return ['ok' => false, 'action' => 'error', 'id' => 0, 'errors' => $validation['errors']];
    }

    if ($edit_id > 0) {
        $ok = update_control($edit_id, $data);

        return [
            'ok' => $ok,
            'action' => $ok ? 'updated' : 'error',
            'id' => $edit_id,
            'errors' => $ok ? [] : ['update_failed'],
        ];
    }

    $new_id = create_control($data);

    return [
        'ok' => $new_id > 0,
        'action' => $new_id > 0 ? 'created' : 'error',
        'id' => $new_id,
        'errors' => $new_id > 0 ? [] : ['create_failed'],
    ];
}

function delete_control(int $id): bool
{
    if ($id <= 0 || !table_exists('ce_control_library')) {
        return false;
    }

    $db = db_open();
    $entSql = ce_control_library_enterprise_filter_sql($db);
    $stmt = $db->prepare('DELETE FROM ce_control_library WHERE id = :id' . $entSql);
    $stmt->execute([':id' => $id]);
    $affected = $stmt->rowCount();
    db_close($db);
    if ($affected > 0) {
        ce_control_library_clear_query_cache();
    }

    return $affected > 0;
}

/**
 * Soft-delete a control by marking status inactive (preferred over hard delete).
 */
function soft_delete_control(int $id): bool
{
    if ($id <= 0 || !table_exists('ce_control_library')) {
        return false;
    }

    $db = db_open();
    $entSql = ce_control_library_enterprise_filter_sql($db);
    $stmt = $db->prepare("UPDATE ce_control_library SET status = 'inactive' WHERE id = :id AND status <> 'inactive'" . $entSql);
    $stmt->execute([':id' => $id]);
    $affected = $stmt->rowCount();
    db_close($db);
    if ($affected > 0) {
        ce_control_library_clear_query_cache();
    }

    return $affected > 0;
}

/**
 * @param array<int, mixed> $ids
 */
function delete_controls(array $ids): int
{
    $deleted = 0;
    foreach ($ids as $id) {
        if (delete_control((int) $id)) {
            $deleted++;
        }
    }

    return $deleted;
}

/**
 * Shared listing for organization / CE control library management pages.
 * Same dataset as get_control_library() (governance CE library + Standard Controls).
 *
 * Note: Distinct from control_library.php::get_all_controls() (static Monte Carlo seed catalog).
 *
 * @return array<int, array<string, mixed>>
 */
function get_all_controls_from_library(?string $framework = null, ?string $domain = null, ?string $status = 'active', ?string $search = null, ?string $lang = null): array
{
    return get_control_library($framework, $domain, $status, $search, $lang);
}

/**
 * Whether the current (or given) user may manage organization controls
 * (system administrator only).
 */
function user_can_manage_organization_controls(?int $user_id = null): bool
{
    $uid = $user_id ?? (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        return false;
    }

    if (!function_exists('rbac_unified_is_system_admin')) {
        require_once realpath(__DIR__ . '/rbac_unified.php');
    }

    return rbac_unified_is_system_admin($uid);
}

/**
 * Sanitize posted control primary-key IDs.
 *
 * @param mixed $raw
 * @return array<int, int>
 */
function ce_control_library_sanitize_ids($raw): array
{
    $ids = [];
    foreach ((array) $raw as $id) {
        if (ctype_digit((string) $id) && (int) $id > 0) {
            $ids[] = (int) $id;
        }
    }

    return array_values(array_unique($ids));
}

/**
 * Return control library IDs that are currently linked to active risk controls.
 *
 * @param array<int, int> $ids
 * @return array<int, int>
 */
function ce_control_library_ids_in_use(array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id) => $id > 0));
    if ($ids === [] || !table_exists('ce_control_library')) {
        return [];
    }

    $db = db_open();
    $placeholders = [];
    $params = [];
    foreach ($ids as $i => $id) {
        $key = ':id_' . $i;
        $placeholders[] = $key;
        $params[$key] = $id;
    }

    $entSql = ce_control_library_enterprise_filter_sql($db);
    $stmt = $db->prepare('SELECT id, control_id FROM ce_control_library WHERE id IN (' . implode(', ', $placeholders) . ')' . $entSql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $in_use = [];
    $check_ce_risk = table_exists('ce_risk_controls');
    $check_risk_controls = table_exists('risk_controls');

    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        $ref = (string) ($row['control_id'] ?? '');
        if ($id <= 0) {
            continue;
        }

        if ($check_ce_risk && $ref !== '') {
            $q = $db->prepare('SELECT COUNT(*) FROM ce_risk_controls WHERE control_id = :cid AND is_active = 1');
            $q->execute([':cid' => $ref]);
            if ((int) $q->fetchColumn() > 0) {
                $in_use[] = $id;
                continue;
            }
        }

        if ($check_risk_controls) {
            $q = $db->prepare('SELECT COUNT(*) FROM risk_controls rc INNER JOIN risks r ON r.id = rc.risk_id WHERE rc.control_id = :id');
            $q->execute([':id' => $id]);
            if ((int) $q->fetchColumn() > 0) {
                $in_use[] = $id;
            }
        }
    }

    db_close($db);

    return array_values(array_unique($in_use));
}

/**
 * Bulk soft-delete organization controls (status → inactive).
 *
 * @param array<int, int> $ids
 * @return array{soft_deleted:int, in_use:array<int, int>, not_found:array<int, int>}
 */
function ce_control_library_bulk_soft_delete(array $ids): array
{
    $ids = ce_control_library_sanitize_ids($ids);
    $result = ['soft_deleted' => 0, 'in_use' => [], 'not_found' => []];
    if ($ids === [] || !table_exists('ce_control_library')) {
        return $result;
    }

    $in_use = ce_control_library_ids_in_use($ids);
    $result['in_use'] = $in_use;
    $eligible = array_values(array_diff($ids, $in_use));
    if ($eligible === []) {
        return $result;
    }

    $db = db_open();
    $entSql = ce_control_library_enterprise_filter_sql($db);
    try {
        $db->beginTransaction();
        foreach ($eligible as $id) {
            $stmt = $db->prepare("UPDATE ce_control_library SET status = 'inactive' WHERE id = :id AND status <> 'inactive'" . $entSql);
            $stmt->execute([':id' => $id]);
            if ($stmt->rowCount() > 0) {
                $result['soft_deleted']++;
            } else {
                // Already inactive or missing (or non-Enterprise Control rejected by domain boundary)
                $check = $db->prepare('SELECT id FROM ce_control_library WHERE id = :id' . $entSql);
                $check->execute([':id' => $id]);
                if (!$check->fetchColumn()) {
                    $result['not_found'][] = $id;
                }
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);
        if (function_exists('write_debug_log')) {
            write_debug_log('ce_control_library_bulk_soft_delete failed: ' . $e->getMessage());
        }
        throw $e;
    }
    db_close($db);
    ce_control_library_clear_query_cache();

    return $result;
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_control_library_static_seed_rows(?string $framework, ?string $domain): array
{
    if (!function_exists('ce_control_library_metadata_seed_data')) {
        require_once __DIR__ . '/ce_control_library_seed.php';
    }

    $out = [];
    foreach (ce_control_library_metadata_seed_data() as $row) {
        if ($framework !== null && $framework !== '' && ($row['framework'] ?? '') !== $framework) {
            continue;
        }
        if ($domain !== null && $domain !== '' && ($row['domain'] ?? '') !== $domain) {
            continue;
        }
        $out[] = ce_control_library_normalize_row($row);
    }

    return $out;
}

function ce_control_library_seed_metadata(): int
{
    ce_control_library_migrate_schema_if_needed();
    if (!table_exists('ce_control_library')) {
        return 0;
    }

    $count = 0;
    $map = ce_control_library_governance_domain_class_map();
    $fallback_domain = (string) (array_key_first($map) ?? '');
    $fallback_class = $fallback_domain !== '' ? (string) (($map[$fallback_domain][0] ?? 'Technical')) : 'Technical';

    foreach (ce_control_library_static_seed_rows(null, null) as $row) {
        if (!isset($row['threat_ids'])) {
            $row['threat_ids'] = [];
        }
        $domain = (string) ($row['domain'] ?? '');
        $control_class = (string) ($row['control_class'] ?? $row['category'] ?? '');
        if (!ce_control_library_validate_domain_control_class($domain, $control_class)) {
            $row['domain'] = $fallback_domain;
            $row['control_class'] = $fallback_class;
        }
        if (get_control_library_by_ref((string) $row['control_id']) !== null) {
            continue;
        }
        create_control($row);
        $count++;
    }

    return $count;
}

/**
 * @param int|string|array<string, mixed> $risk
 * @return array<string, mixed>
 */
function ce_control_library_resolve_risk_context($risk): array
{
    if (is_array($risk)) {
        if (isset($risk[0]) && is_array($risk[0]) && !isset($risk['id']) && !isset($risk['subject'])) {
            $risk = $risk[0];
        }

        return $risk;
    }

    $id = (int) $risk;
    if ($id <= 0) {
        return [];
    }

    // Lightweight read — avoid get_risk_by_id() (can re-enter scoring cache/persist loops on view pages).
    $row = ce_control_library_load_risk_row_for_recommendation($id);
    if ($row !== []) {
        return $row;
    }

    return ['id' => $id];
}

/**
 * Fetch only fields needed for recommendation matching.
 *
 * @return array<string, mixed>
 */
function ce_control_library_load_risk_row_for_recommendation(int $risk_id): array
{
    if ($risk_id <= 0 || !function_exists('db_open') || !function_exists('table_exists') || !table_exists('risks')) {
        return [];
    }

    static $cache = [];
    if (isset($cache[$risk_id])) {
        return $cache[$risk_id];
    }

    $cols = ['id', 'subject', 'notes', 'category', 'threat_catalog_mapping'];
    foreach (['confidentiality_impact', 'integrity_impact', 'availability_impact', 'assessment'] as $optional) {
        if (function_exists('field_exists_in_table') && field_exists_in_table($optional, 'risks')) {
            $cols[] = $optional;
        }
    }

    try {
        $db = db_open();
        $sql = 'SELECT ' . implode(', ', $cols) . ' FROM risks WHERE id = :id LIMIT 1';
        $stmt = $db->prepare($sql);
        $stmt->execute([':id' => $risk_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        db_close($db);
    } catch (Throwable $e) {
        $row = [];
    }

    if ($row !== [] && function_exists('table_exists') && table_exists('tags') && table_exists('tags_taggees')) {
        try {
            $db = db_open();
            $stmt = $db->prepare("
                SELECT GROUP_CONCAT(DISTINCT t.tag ORDER BY t.tag ASC SEPARATOR ',') AS risk_tags
                FROM tags_taggees tt
                INNER JOIN tags t ON t.id = tt.tag_id
                WHERE tt.taggee_id = :id AND tt.type = 'risk'
            ");
            $stmt->execute([':id' => $risk_id]);
            $tags = (string) ($stmt->fetchColumn() ?: '');
            db_close($db);
            if ($tags !== '') {
                $row['risk_tags'] = $tags;
            }
        } catch (Throwable $e) {
            // Tags are optional for matching.
        }
    }

    $cache[$risk_id] = is_array($row) ? $row : [];

    return $cache[$risk_id];
}

/**
 * @param array<string, mixed> $context
 * @return array{C:string,I:string,A:string}
 */
function ce_control_library_risk_cia_levels(array $context): array
{
    if (isset($context['cia']) && is_array($context['cia'])) {
        $cia = $context['cia'];
        $normalize = static function ($value): string {
            if (is_numeric($value)) {
                return ce_control_library_numeric_to_level((int) $value);
            }
            $level = strtolower(trim((string) $value));

            return in_array($level, ['low', 'medium', 'high'], true) ? $level : 'medium';
        };

        return [
            'C' => $normalize($cia['C'] ?? $cia['confidentiality'] ?? 'medium'),
            'I' => $normalize($cia['I'] ?? $cia['integrity'] ?? 'medium'),
            'A' => $normalize($cia['A'] ?? $cia['availability'] ?? 'medium'),
        ];
    }

    return [
        'C' => ce_control_library_numeric_to_level((int) ($context['confidentiality_impact'] ?? 0)),
        'I' => ce_control_library_numeric_to_level((int) ($context['integrity_impact'] ?? 0)),
        'A' => ce_control_library_numeric_to_level((int) ($context['availability_impact'] ?? 0)),
    ];
}

function ce_control_library_numeric_to_level(int $score): string
{
    if ($score >= 4) {
        return 'high';
    }
    if ($score >= 2) {
        return 'medium';
    }

    return 'low';
}

/**
 * @param array<string, mixed> $context
 * @return array<int, string>
 */
function ce_control_library_extract_risk_keywords(array $context): array
{
    $text = strtolower(implode(' ', array_filter([
        (string) ($context['subject'] ?? ''),
        (string) ($context['notes'] ?? ''),
        (string) ($context['category'] ?? ''),
        (string) ($context['risk_tags'] ?? ''),
    ])));

    $keywords = [];
    $vocab = [
        'access', 'authentication', 'authorization', 'identity', 'mfa', 'password',
        'encrypt', 'crypto', 'tls', 'backup', 'recovery', 'incident', 'breach',
        'log', 'monitor', 'audit', 'siem', 'network', 'firewall', 'malware',
        'patch', 'vulnerability', 'data', 'privacy', 'vendor', 'cloud',
    ];
    foreach ($vocab as $word) {
        if (str_contains($text, $word)) {
            $keywords[] = $word;
        }
    }

    return array_values(array_unique($keywords));
}

/**
 * @param array<string, mixed> $context
 * @return int[]
 */
function ce_control_library_extract_risk_threat_ids(array $context): array
{
    $raw = $context['threat_catalog_mapping'] ?? $context['threat_ids'] ?? '';
    if (is_array($raw)) {
        return array_values(array_unique(array_map('intval', $raw)));
    }
    $text = trim((string) $raw);
    if ($text === '') {
        return [];
    }

    return array_values(array_unique(array_filter(array_map('intval', explode(',', $text)))));
}

function ce_control_library_risk_phase(array $context): string
{
    $raw = strtolower(trim((string) ($context['risk_phase'] ?? $context['phase'] ?? $context['function'] ?? '')));
    if (in_array($raw, CE_CSF_FUNCTIONS, true)) {
        return $raw;
    }
    $function_map = [
        '1' => 'identify',
        '2' => 'protect',
        '3' => 'detect',
        '4' => 'respond',
        '5' => 'recover',
    ];
    $func_id = (string) ($context['risk_function'] ?? '');
    if (isset($function_map[$func_id])) {
        return $function_map[$func_id];
    }

    return '';
}

function ce_control_library_needed_control_type(array $context): string
{
    $phase = ce_control_library_risk_phase($context);
    return match ($phase) {
        'identify', 'protect' => 'preventive',
        'detect' => 'detective',
        'respond', 'recover' => 'corrective',
        default => '',
    };
}

/**
 * @param array<string, mixed> $control
 * @param array<int, string> $keywords
 * @param array<string, mixed> $context
 * @param array{C:string,I:string,A:string} $risk_cia
 * @deprecated Prefer ce_control_library_score_control() with build_recommendation_risk().
 */
function ce_control_library_match_score(
    array $control,
    array $keywords,
    array $context,
    array $risk_cia
): float {
    $risk = [
        'threat_ids' => ce_control_library_extract_risk_threat_ids($context),
        'cia' => $risk_cia,
        'domain' => trim((string) ($context['domain'] ?? $context['risk_domain'] ?? $context['category'] ?? '')),
        'control_class' => trim((string) ($context['control_class'] ?? $context['risk_control_class'] ?? '')),
        'keywords' => $keywords,
    ];

    return ce_control_library_score_control($control, $risk)['score'];
}

/**
 * @param array<string, mixed> $control
 * @param array{C:string,I:string,A:string} $risk_cia
 */
function ce_control_library_relevance_rank(array $control, array $risk_cia): float
{
    $cia = (array) ($control['cia'] ?? []);
    $rank = 0.0;
    foreach (['C', 'I', 'A'] as $axis) {
        $rank += ce_control_library_level_rank((string) ($cia[$axis] ?? 'medium'))
            * ce_control_library_level_rank($risk_cia[$axis] ?? 'medium');
    }

    return $rank;
}

function ce_control_library_level_rank(string $level): int
{
    return match (strtolower($level)) {
        'high' => 3,
        'medium' => 2,
        default => 1,
    };
}

/** @deprecated Use ce_control_library_seed_metadata() */
function ce_control_library_seed_iso(): int
{
    return ce_control_library_seed_metadata();
}

/** @deprecated Legacy alias */
function ce_iso_control_library_static_rows(?string $domain, ?string $type): array
{
    return ce_control_library_static_seed_rows(null, $domain);
}
