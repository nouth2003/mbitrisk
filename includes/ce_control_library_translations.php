<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

const CE_CONTROL_LIBRARY_DEFAULT_LANG = 'en';
const CE_CONTROL_LIBRARY_SUPPORTED_LANGS = ['en', 'vi'];
const CE_CONTROL_LIBRARY_TRANSLATABLE_FIELDS = [
    'title',
    'description',
    'use_cases',
    'implementation_guidance',
    'ai_summary',
];

function ce_control_library_resolve_lang(?string $lang = null): string
{
    if ($lang !== null && $lang !== '') {
        $lang = strtolower(substr(trim($lang), 0, 5));
        if (in_array($lang, CE_CONTROL_LIBRARY_SUPPORTED_LANGS, true)) {
            return $lang;
        }
    }

    if (!empty($_SESSION['lang'])) {
        $session_lang = strtolower(substr(trim((string) $_SESSION['lang']), 0, 5));
        if (in_array($session_lang, CE_CONTROL_LIBRARY_SUPPORTED_LANGS, true)) {
            return $session_lang;
        }
    }

    return CE_CONTROL_LIBRARY_DEFAULT_LANG;
}

function ce_control_library_translations_table_exists(): bool
{
    return function_exists('table_exists') && table_exists('ce_control_library_translations');
}

function ce_control_library_translations_ensure_schema(): bool
{
    static $done = false;
    if ($done) {
        return true;
    }

    if (!function_exists('db_open')) {
        return false;
    }

    $db = db_open();
    $db->exec("
        CREATE TABLE IF NOT EXISTS ce_control_library_translations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            control_id VARCHAR(64) NOT NULL,
            field_name VARCHAR(50) NOT NULL,
            language VARCHAR(5) NOT NULL,
            content TEXT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_control_field_lang (control_id, field_name, language),
            INDEX idx_control_id (control_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    db_close($db);
    $done = true;

    return true;
}

function ce_control_library_translations_migrate_seed_if_needed(): int
{
    if (!function_exists('table_exists') || !table_exists('ce_control_library')) {
        return 0;
    }

    ce_control_library_translations_ensure_schema();

    if (function_exists('get_setting') && get_setting('ce_control_library_i18n_seeded') === '1') {
        return 0;
    }

    $db = db_open();
    $stmt = $db->query('SELECT control_id, title, description, use_cases, implementation_guidance, ai_summary FROM ce_control_library');
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    db_close($db);

    $count = 0;
    foreach ((array) $rows as $row) {
        $control_id = trim((string) ($row['control_id'] ?? ''));
        if ($control_id === '') {
            continue;
        }
        foreach (CE_CONTROL_LIBRARY_TRANSLATABLE_FIELDS as $field) {
            $content = trim((string) ($row[$field] ?? ''));
            if ($content === '') {
                continue;
            }
            if (ce_save_control_translation($control_id, $field, CE_CONTROL_LIBRARY_DEFAULT_LANG, $content)) {
                $count++;
            }
        }
    }

    if (function_exists('set_setting')) {
        set_setting('ce_control_library_i18n_seeded', '1');
    }

    ce_control_library_clear_translation_cache();

    return $count;
}

function ce_control_library_translation_field_is_valid(string $field): bool
{
    return in_array($field, CE_CONTROL_LIBRARY_TRANSLATABLE_FIELDS, true);
}

function ce_control_library_clear_translation_cache(): void
{
    unset($GLOBALS['ce_control_library_translation_cache']);
}

/**
 * @return array<string, string>
 */
function ce_get_control_translation(string $control_id, string $field, string $lang): string
{
    $resolved = ce_get_control_translation_resolved($control_id, $field, $lang);

    return (string) ($resolved['value'] ?? '');
}

/**
 * @return array{value:string, source:string}
 */
function ce_get_control_translation_resolved(string $control_id, string $field, string $lang): array
{
    $control_id = trim($control_id);
    $field = trim($field);
    $lang = ce_control_library_resolve_lang($lang);

    if ($control_id === '' || !ce_control_library_translation_field_is_valid($field)) {
        return ['value' => '', 'source' => 'missing'];
    }

    $bulk = ce_control_library_get_translations_bulk([$control_id], $lang);

    return ce_control_library_translation_resolve_field(
        $bulk[$control_id] ?? [],
        $field,
        $lang,
        ''
    );
}

function ce_save_control_translation(string $control_id, string $field, string $lang, string $content): bool
{
    $control_id = trim($control_id);
    $field = trim($field);
    $lang = ce_control_library_resolve_lang($lang);
    $content = trim($content);

    if ($control_id === '' || !ce_control_library_translation_field_is_valid($field)) {
        return false;
    }

    ce_control_library_translations_ensure_schema();

    if (!ce_control_library_translations_table_exists()) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare("
        INSERT INTO ce_control_library_translations (control_id, field_name, language, content)
        VALUES (:control_id, :field_name, :language, :content)
        ON DUPLICATE KEY UPDATE
            content = VALUES(content),
            updated_at = CURRENT_TIMESTAMP
    ");
    $ok = $stmt->execute([
        ':control_id' => $control_id,
        ':field_name' => $field,
        ':language' => $lang,
        ':content' => $content,
    ]);
    db_close($db);

    if ($ok) {
        ce_control_library_clear_translation_cache();
        if (function_exists('ce_control_library_clear_query_cache')) {
            ce_control_library_clear_query_cache();
        }
    }

    return (bool) $ok;
}

/**
 * @param array<string, array<string, string>> $translations_by_lang
 */
function ce_control_library_save_translations_bulk(string $control_id, array $translations_by_lang): void
{
    $control_id = trim($control_id);
    if ($control_id === '') {
        return;
    }

    foreach ($translations_by_lang as $lang => $fields) {
        if (!is_array($fields)) {
            continue;
        }
        $lang = ce_control_library_resolve_lang((string) $lang);
        foreach ($fields as $field => $content) {
            if (!ce_control_library_translation_field_is_valid((string) $field)) {
                continue;
            }
            ce_save_control_translation($control_id, (string) $field, $lang, (string) $content);
        }
    }
}

/**
 * @param array<int, string> $control_ids
 * @return array<string, array<string, array<string, string>>>
 */
function ce_control_library_get_translations_bulk(array $control_ids, ?string $lang = null): array
{
    $control_ids = array_values(array_unique(array_filter(array_map('strval', $control_ids))));
    if ($control_ids === [] || !ce_control_library_translations_table_exists()) {
        return [];
    }

    $lang = ce_control_library_resolve_lang($lang);
    $langs = array_values(array_unique([$lang, CE_CONTROL_LIBRARY_DEFAULT_LANG]));
    sort($langs);

    $cache_key = md5(implode('|', $control_ids) . '|' . implode('|', $langs));
    if (!isset($GLOBALS['ce_control_library_translation_cache']) || !is_array($GLOBALS['ce_control_library_translation_cache'])) {
        $GLOBALS['ce_control_library_translation_cache'] = [];
    }
    if (isset($GLOBALS['ce_control_library_translation_cache'][$cache_key])) {
        return $GLOBALS['ce_control_library_translation_cache'][$cache_key];
    }

    $db = db_open();
    $id_placeholders = [];
    $params = [];
    foreach ($control_ids as $idx => $control_id) {
        $key = ':cid_' . $idx;
        $id_placeholders[] = $key;
        $params[$key] = $control_id;
    }

    $lang_placeholders = [];
    foreach ($langs as $idx => $language) {
        $key = ':lang_' . $idx;
        $lang_placeholders[] = $key;
        $params[$key] = $language;
    }

    $sql = '
        SELECT control_id, field_name, language, content
        FROM ce_control_library_translations
        WHERE control_id IN (' . implode(', ', $id_placeholders) . ')
          AND language IN (' . implode(', ', $lang_placeholders) . ')
    ';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $result = [];
    foreach ($rows as $row) {
        $cid = (string) ($row['control_id'] ?? '');
        $field = (string) ($row['field_name'] ?? '');
        $language = (string) ($row['language'] ?? '');
        if ($cid === '' || $field === '' || $language === '') {
            continue;
        }
        if (!isset($result[$cid])) {
            $result[$cid] = [];
        }
        if (!isset($result[$cid][$language])) {
            $result[$cid][$language] = [];
        }
        $result[$cid][$language][$field] = (string) ($row['content'] ?? '');
    }

    $GLOBALS['ce_control_library_translation_cache'][$cache_key] = $result;

    return $result;
}

/**
 * @return array<string, array<string, string>>
 */
function ce_control_library_get_translations_for_control(string $control_id): array
{
    $control_id = trim($control_id);
    if ($control_id === '' || !ce_control_library_translations_table_exists()) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare('
        SELECT field_name, language, content
        FROM ce_control_library_translations
        WHERE control_id = :control_id
    ');
    $stmt->execute([':control_id' => $control_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $result = [];
    foreach ($rows as $row) {
        $language = (string) ($row['language'] ?? '');
        $field = (string) ($row['field_name'] ?? '');
        if ($language === '' || $field === '') {
            continue;
        }
        if (!isset($result[$language])) {
            $result[$language] = [];
        }
        $result[$language][$field] = (string) ($row['content'] ?? '');
    }

    return $result;
}

/**
 * @param array<string, array<string, string>> $translations
 * @return array{value:string, source:string}
 */
function ce_control_library_translation_resolve_field(
    array $translations,
    string $field,
    string $lang,
    string $base_value
): array {
    $requested = trim((string) ($translations[$lang][$field] ?? ''));
    if ($requested !== '') {
        return ['value' => $requested, 'source' => $lang];
    }

    $english = trim((string) ($translations[CE_CONTROL_LIBRARY_DEFAULT_LANG][$field] ?? ''));
    if ($english !== '') {
        return ['value' => $english, 'source' => CE_CONTROL_LIBRARY_DEFAULT_LANG];
    }

    $base_value = trim($base_value);
    if ($base_value !== '') {
        return ['value' => $base_value, 'source' => 'base'];
    }

    return ['value' => '', 'source' => 'missing'];
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function ce_control_library_apply_translations_to_rows(array $rows, ?string $lang = null): array
{
    if ($rows === []) {
        return [];
    }

    $lang = ce_control_library_resolve_lang($lang);
    $control_ids = array_values(array_unique(array_filter(array_map(
        static fn (array $row): string => trim((string) ($row['control_id'] ?? '')),
        $rows
    ))));
    $translations = ce_control_library_get_translations_bulk($control_ids, $lang);

    return array_map(static function (array $row) use ($translations, $lang): array {
        $control_id = trim((string) ($row['control_id'] ?? ''));
        $control_translations = $translations[$control_id] ?? [];

        foreach (CE_CONTROL_LIBRARY_TRANSLATABLE_FIELDS as $field) {
            $base_value = (string) ($row[$field] ?? '');
            $resolved = ce_control_library_translation_resolve_field(
                $control_translations,
                $field,
                $lang,
                $base_value
            );
            $english = ce_control_library_translation_resolve_field(
                $control_translations,
                $field,
                CE_CONTROL_LIBRARY_DEFAULT_LANG,
                $base_value
            );

            $row[$field . '_en'] = $english['value'] !== '' ? $english['value'] : $base_value;
            $row[$field] = $resolved['value'] !== '' ? $resolved['value'] : $base_value;
            $row['translation_source'][$field] = $resolved['source'];
        }

        $row['name'] = (string) ($row['title'] ?? $row['name'] ?? '');
        $row['lang'] = $lang;

        return $row;
    }, $rows);
}

/**
 * Persist EN base columns and optional translation payloads.
 *
 * @param array<string, mixed> $data
 * @param array<string, array<string, string>> $translations_by_lang
 */
function ce_control_library_persist_translations(string $control_id, array $data, array $translations_by_lang = []): void
{
    $control_id = trim($control_id);
    if ($control_id === '') {
        return;
    }

    $payload = $translations_by_lang;
    if (!isset($payload[CE_CONTROL_LIBRARY_DEFAULT_LANG])) {
        $payload[CE_CONTROL_LIBRARY_DEFAULT_LANG] = [];
    }

    foreach (CE_CONTROL_LIBRARY_TRANSLATABLE_FIELDS as $field) {
        if (array_key_exists($field, $data)) {
            $payload[CE_CONTROL_LIBRARY_DEFAULT_LANG][$field] = (string) $data[$field];
        }
    }

    ce_control_library_save_translations_bulk($control_id, $payload);
}

/**
 * @param array<string, string> $post
 * @return array<string, array<string, string>>
 */
function ce_control_library_translations_from_post(array $post): array
{
    $result = [];
    foreach (CE_CONTROL_LIBRARY_SUPPORTED_LANGS as $lang) {
        $result[$lang] = [];
        foreach (CE_CONTROL_LIBRARY_TRANSLATABLE_FIELDS as $field) {
            $key = $field . '_' . $lang;
            if (array_key_exists($key, $post)) {
                $result[$lang][$field] = trim((string) $post[$key]);
            }
        }
    }

    return $result;
}
