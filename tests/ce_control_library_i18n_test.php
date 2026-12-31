<?php

declare(strict_types=1);

/**
 * CE Control Library i18n — fallback + persistence tests.
 *
 * Run: php tests/ce_control_library_i18n_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_control_library_db.php';

$failures = 0;

function i18n_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

// --- Unit: language resolution ---

$_SESSION['lang'] = 'vi';
i18n_assert(ce_control_library_resolve_lang(null) === 'vi', 'resolve_lang uses session when set');
i18n_assert(ce_control_library_resolve_lang('en') === 'en', 'resolve_lang explicit en');
i18n_assert(ce_control_library_resolve_lang('fr') === 'vi', 'resolve_lang rejects unsupported and keeps session');
unset($_SESSION['lang']);
i18n_assert(ce_control_library_resolve_lang(null) === 'en', 'resolve_lang defaults to en without session');
i18n_assert(ce_control_library_resolve_lang('VI') === 'vi', 'resolve_lang normalizes case');

// --- Unit: field fallback chain ---

$translations = [
    'en' => [
        'title' => 'English Title',
        'description' => 'English Description',
    ],
    'vi' => [
        'title' => 'Tiêu đề tiếng Việt',
    ],
];

$vi_title = ce_control_library_translation_resolve_field($translations, 'title', 'vi', 'Base Title');
i18n_assert($vi_title['value'] === 'Tiêu đề tiếng Việt', 'vi translation used when present');
i18n_assert($vi_title['source'] === 'vi', 'vi source reported');

$vi_desc = ce_control_library_translation_resolve_field($translations, 'description', 'vi', 'Base Description');
i18n_assert($vi_desc['value'] === 'English Description', 'missing vi falls back to en translation');
i18n_assert($vi_desc['source'] === 'en', 'en fallback source reported');

$empty_translations = [];
$base_only = ce_control_library_translation_resolve_field($empty_translations, 'title', 'vi', 'Base Only Title');
i18n_assert($base_only['value'] === 'Base Only Title', 'empty translations fall back to base column');
i18n_assert($base_only['source'] === 'base', 'base fallback source reported');

$missing = ce_control_library_translation_resolve_field($empty_translations, 'title', 'vi', '');
i18n_assert($missing['value'] === '' && $missing['source'] === 'missing', 'empty field returns missing');

// --- Unit: POST parser ---

$post = [
    'title_en' => ' EN Title ',
    'title_vi' => ' VI Title ',
    'description_en' => 'EN Desc',
    'ai_summary_vi' => 'Tom tat AI',
];
$parsed = ce_control_library_translations_from_post($post);
i18n_assert(($parsed['en']['title'] ?? '') === 'EN Title', 'post parser trims en title');
i18n_assert(($parsed['vi']['title'] ?? '') === 'VI Title', 'post parser reads vi title');
i18n_assert(($parsed['vi']['ai_summary'] ?? '') === 'Tom tat AI', 'post parser maps ai_summary_vi');

// --- Unit: AI always uses English fields ---

$localized_control = [
    'control_id' => 'TEST-AI-1',
    'title' => 'Tiêu đề VI',
    'title_en' => 'English Policy Title',
    'ai_summary' => 'Tom tat VI',
    'ai_summary_en' => 'English AI summary',
    'description_en' => 'English description body',
    'threats' => [['id' => 1, 'name' => 'Threat A']],
    'score' => 80,
    'explanation' => ['summary' => ['matched']],
];
$ai = ce_control_library_ai_input_from_top([$localized_control]);
i18n_assert(($ai[0]['title'] ?? '') === 'English Policy Title', 'AI input uses title_en not localized title');
i18n_assert(($ai[0]['summary'] ?? '') === 'English AI summary', 'AI input uses ai_summary_en');
i18n_assert(($ai[0]['description'] ?? '') === 'English description body', 'AI input uses description_en');

// --- Integration: DB persistence + get_control_library fallback ---

$ran_db = false;
if (function_exists('db_open') && function_exists('table_exists') && table_exists('ce_control_library')) {
    ce_control_library_migrate_schema_if_needed();
    ce_control_library_translations_ensure_schema();

    $domains = ce_control_library_admin_control_class_names();
    $domain = (string) ($domains[0] ?? '');
    if ($domain !== '' && ce_control_library_translations_table_exists()) {
        $ran_db = true;
        $test_control_id = 'TEST-I18N-' . substr(sha1((string) microtime(true)), 0, 8);

        $payload = [
            'control_id' => $test_control_id,
            'title' => 'Integration EN Title',
            'description' => 'Integration EN Description',
            'framework' => 'ISO 27001',
            'domain' => $domain,
            'control_class' => $domain,
            'confidentiality_impact' => 'medium',
            'integrity_impact' => 'medium',
            'availability_impact' => 'medium',
            'status' => 'inactive',
            'is_custom' => true,
        ];

        $new_id = create_control($payload);
        i18n_assert($new_id > 0, 'create_control succeeds for i18n integration fixture');

        ce_control_library_clear_query_cache();
        ce_control_library_clear_translation_cache();

        $saved_vi = ce_save_control_translation($test_control_id, 'title', 'vi', 'Tiêu đề tích hợp VI');
        i18n_assert($saved_vi, 'ce_save_control_translation persists vi title');

        $read_vi = ce_get_control_translation($test_control_id, 'title', 'vi');
        i18n_assert($read_vi === 'Tiêu đề tích hợp VI', 'ce_get_control_translation reads vi title');

        $updated = ce_save_control_translation($test_control_id, 'title', 'vi', 'Tiêu đề cập nhật');
        i18n_assert($updated, 'upsert updates existing vi translation');
        i18n_assert(
            ce_get_control_translation($test_control_id, 'title', 'vi') === 'Tiêu đề cập nhật',
            'upsert overwrites vi translation on duplicate key'
        );

        ce_control_library_persist_translations($test_control_id, $payload, [
            'vi' => [
                'description' => 'Mô tả tiếng Việt',
                'use_cases' => 'Kịch bản VI',
            ],
        ]);

        $by_ref_vi = get_control_library_by_ref($test_control_id, 'vi');
        i18n_assert(($by_ref_vi['title'] ?? '') === 'Tiêu đề cập nhật', 'get_control_library_by_ref returns vi title');
        i18n_assert(($by_ref_vi['description'] ?? '') === 'Mô tả tiếng Việt', 'get_control_library_by_ref returns vi description');
        i18n_assert(
            ($by_ref_vi['title_en'] ?? '') === 'Integration EN Title',
            'get_control_library_by_ref keeps title_en for AI'
        );

        $by_ref_en = get_control_library_by_ref($test_control_id, 'en');
        i18n_assert(($by_ref_en['title'] ?? '') === 'Integration EN Title', 'get_control_library_by_ref en returns english title');

        $listed = get_control_library(null, null, 'inactive', $test_control_id, 'vi');
        $listed_row = null;
        foreach ($listed as $row) {
            if (($row['control_id'] ?? '') === $test_control_id) {
                $listed_row = $row;
                break;
            }
        }
        i18n_assert($listed_row !== null, 'get_control_library finds inactive test control by search');
        i18n_assert(
            ($listed_row['title'] ?? '') === 'Tiêu đề cập nhật',
            'get_control_library applies vi translation in list'
        );

        // Cleanup
        $db = db_open();
        $db->prepare('DELETE FROM ce_control_library_translations WHERE control_id = :cid')
            ->execute([':cid' => $test_control_id]);
        delete_control($new_id);
        db_close($db);
        ce_control_library_clear_query_cache();
        ce_control_library_clear_translation_cache();

        i18n_assert(get_control_library_by_ref($test_control_id) === null, 'cleanup removes test control');
    }
}

if (!$ran_db) {
    echo "SKIP: DB integration tests (ce_control_library or translations table unavailable)\n";
}

echo $failures === 0
    ? "\nAll CE Control Library i18n tests passed.\n"
    : "\n{$failures} test(s) failed.\n";

exit($failures === 0 ? 0 : 1);
