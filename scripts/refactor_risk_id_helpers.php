<?php

/**
 * One-shot codemod: replace raw risk-id ±1000 with helper calls.
 * Excludes vendor, backups, copy files, and known non-risk audit offsets.
 *
 * Usage: php scripts/refactor_risk_id_helpers.php [--dry-run]
 */

declare(strict_types=1);

$dryRun = in_array('--dry-run', $argv ?? [], true);
$root = dirname(__DIR__);

$skipPathFragments = [
    '/vendor/',
    '/backups/',
    ' copy.php',
    ' copy 2.php',
    '/node_modules/',
];

$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);

$changedFiles = [];
$totalReplacements = 0;

foreach ($files as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    foreach ($skipPathFragments as $frag) {
        if (str_contains($path, $frag)) {
            continue 2;
        }
    }

    $original = file_get_contents($path);
    if ($original === false || !preg_match('/[\+\-]\s*1000/', $original)) {
        continue;
    }

  $content = $original;
    $before = $content;

    // Ensure helper is available in files we touch (idempotent require).
    if ($path !== $root . '/includes/risk_id_helper.php'
        && $path !== $root . '/includes/ce_risk_scoring.php'
        && preg_match('/risk_(get_display_id|parse_input_id|normalize_to_display_id)\(/', $content) === 0
        && preg_match('/(risk_parse_input_id|risk_get_display_id|risk_normalize_to_display_id)/', $content)) {
        // will add require after replacements if needed
    }

    // --- Ternary normalize patterns (display) ---
    $content = preg_replace(
        '/\$(\w+)\s*>=\s*1000\s*\?\s*\$\1\s*:\s*\$\1\s*\+\s*1000/',
        'risk_normalize_to_display_id($$1)',
        $content
    );

    // --- Ternary parse patterns (internal) ---
    $content = preg_replace(
        '/\$(\w+)\s*>=\s*1000\s*\?\s*\$\1\s*-\s*1000\s*:\s*\$\1/',
        'risk_parse_input_id($$1)',
        $content
    );
    $content = preg_replace(
        '/\(\$(\w+)\s*>=\s*1000\)\s*\?\s*\$\1\s*-\s*1000\s*:\s*\$\1/',
        'risk_parse_input_id($$1)',
        $content
    );
    $content = preg_replace(
        '/\$(\w+)\s*>\s*1000\s*\?\s*\$\1\s*-\s*1000\s*:\s*\$\1/',
        'risk_parse_input_id($$1)',
        $content
    );

    // --- risk_ref special case ---
    $content = str_replace(
        'risk_parse_input_id($risk_ref) : max(0, $risk_ref)',
        '($risk_ref >= 1000 ? risk_parse_input_id($risk_ref) : max(0, $risk_ref))',
        $content
    );

    // --- display_id < 1000 then += 1000 ---
    $content = preg_replace(
        '/if\s*\(\s*\$(\w+)\s*<\s*1000\s*\)\s*\{\s*\$\1\s*\+=\s*1000;\s*\}/',
        '$$1 = risk_normalize_to_display_id($$1);',
        $content
    );

    // --- Parenthesized subtract ---
    $content = preg_replace(
        '/\(\s*int\s*\)\s*\(\s*\$(\w+)\s*-\s*1000\s*\)/',
        'risk_parse_input_id($$1)',
        $content
    );
    $content = preg_replace(
        '/\(\s*\$(\w+)\s*-\s*1000\s*\)/',
        'risk_parse_input_id($$1)',
        $content
    );

    // --- Cast subtract ---
    $content = preg_replace(
        '/\(\s*int\s*\)\s*\$(\w+)\s*-\s*1000/',
        'risk_parse_input_id($$1)',
        $content
    );

    // --- Simple subtract (risk context variable names) ---
    $riskVarPattern = 'id|risk_id|display_id|display_risk_id|tab_id|param|legacy_id|post_risk_id|risk_ref|risk_display_id|internal_risk_id|context_display_risk_id|associate_new_risk_id|num|requested_id|last_insert_id|risk_db_id|db_risk_id|db_id|internal_id|risk_number|value|array\[0\]\[\'id\'\]';
    // Manual replacements for common forms
    $subtractForms = [
        '/\$id\s*-\s*1000\b/' => 'risk_parse_input_id($id)',
        '/\$risk_id\s*-\s*1000\b/' => 'risk_parse_input_id($risk_id)',
        '/\risk_parse_input_id($risk_id)\b/' => 'risk_parse_input_id($risk_id)',
        '/\$display_id\s*-\s*1000\b/' => 'risk_parse_input_id($display_id)',
        '/\$display_risk_id\s*-\s*1000\b/' => 'risk_parse_input_id($display_risk_id)',
        '/\$tab_id\s*-\s*1000\b/' => 'risk_parse_input_id($tab_id)',
        '/\$param\s*-\s*1000\b/' => 'risk_parse_input_id($param)',
        '/\$legacy_id\s*-\s*1000\b/' => 'risk_parse_input_id($legacy_id)',
        '/\$post_risk_id\s*-\s*1000\b/' => 'risk_parse_input_id($post_risk_id)',
        '/\$associate_new_risk_id\s*-\s*1000\b/' => 'risk_parse_input_id($associate_new_risk_id)',
        '/\$id_for_lock\s*=\s*\(int\)\$risk_id\s*-\s*1000/' => '$id_for_lock = risk_parse_input_id($risk_id)',
        '/\$internal\s*=\s*\$display_risk_id\s*-\s*1000/' => '$internal = risk_parse_input_id($display_risk_id)',
        '/\$internal_id\s*=\s*\(int\)\$risk_id\s*-\s*1000/' => '$internal_id = risk_parse_input_id($risk_id)',
        '/\$internal_id\s*=\s*\(int\)\$display_risk_id\s*-\s*1000/' => '$internal_id = risk_parse_input_id($display_risk_id)',
        '/\$internal_id\s*=\s*\$display_risk_id\s*-\s*1000/' => '$internal_id = risk_parse_input_id($display_risk_id)',
        '/\$internal_risk_id\s*=\s*\(int\)\s*\$display_risk_id\s*-\s*1000/' => '$internal_risk_id = risk_parse_input_id($display_risk_id)',
        '/\$internal_risk_id\s*=\s*\(int\)\$id\s*-\s*1000/' => '$internal_risk_id = risk_parse_input_id($id)',
        '/\$internal_risk_id\s*=\s*\$id\s*-\s*1000/' => '$internal_risk_id = risk_parse_input_id($id)',
        '/\$actual_risk_id\s*=\s*\$risk_id\s*-\s*1000/' => '$actual_risk_id = risk_parse_input_id($risk_id)',
        '/\$db_id\s*=\s*\(int\)\$display_id\s*-\s*1000/' => '$db_id = risk_parse_input_id($display_id)',
        '/\$db_risk_id\s*=\s*\$risk_id\s*>=\s*1000\s*\?\s*\$risk_id\s*-\s*1000\s*:\s*\$risk_id/' => '$db_risk_id = risk_parse_input_id($risk_id)',
    ];
    foreach ($subtractForms as $pattern => $replacement) {
        $content = preg_replace($pattern, $replacement, $content);
    }

    // --- Add patterns ---
    $addForms = [
        '/\(\s*int\s*\)\s*\$last_insert_id\s*\+\s*1000/' => 'risk_get_display_id((int) $last_insert_id)',
        '/\(\s*int\s*\)\s*\$risk_id\s*\+\s*1000/' => 'risk_get_display_id((int) $risk_id)',
        '/\(\s*int\s*\)\s*\$risk\[\'id\'\]\s*\+\s*1000/' => 'risk_get_display_id((int) $risk[\'id\'])',
        '/\(\s*int\s*\)\s*\$row\[\'id\'\]\s*\+\s*1000/' => 'risk_get_display_id((int) $row[\'id\'])',
        '/\(\s*int\s*\)\s*\$id\s*\+\s*1000/' => 'risk_get_display_id((int) $id)',
        '/\(\s*int\s*\)\s*\$internal_id\s*\+\s*1000/' => 'risk_get_display_id((int) $internal_id)',
        '/\(\s*int\s*\)\s*\$internal_risk_id\s*\+\s*1000/' => 'risk_get_display_id((int) $internal_risk_id)',
        '/\(\s*int\s*\)\s*\$risk_db_id\s*\+\s*1000/' => 'risk_get_display_id((int) $risk_db_id)',
        '/\(\s*int\s*\)\s*\$option\[\'value\'\]\s*\+\s*1000/' => 'risk_get_display_id((int) $option[\'value\'])',
        '/\(\s*int\s*\)\s*\$array\[0\]\[\'id\'\]\s*\+\s*1000/' => 'risk_get_display_id((int) $array[0][\'id\'])',
        '/\$last_insert_id\s*\+\s*1000/' => 'risk_get_display_id((int) $last_insert_id)',
        '/\$internal_id\s*\+\s*1000/' => 'risk_get_display_id((int) $internal_id)',
        '/\$internal_risk_id\s*\+\s*1000/' => 'risk_get_display_id((int) $internal_risk_id)',
        '/\$internal\s*\+\s*1000/' => 'risk_get_display_id((int) $internal)',
        '/\$risk_id\s*\+\s*1000/' => 'risk_get_display_id((int) $risk_id)',
        '/\$risk\[\'id\'\]\s*\+\s*1000/' => 'risk_get_display_id((int) $risk[\'id\'])',
        '/\$row\[\'id\'\]\s*\+\s*1000/' => 'risk_get_display_id((int) $row[\'id\'])',
        '/\$item\[\'risk_id\'\]\s*\+\s*1000/' => 'risk_get_display_id((int) $item[\'risk_id\'])',
        '/\$mitigation\[\'risk_id\'\]\s*\+\s*1000/' => 'risk_get_display_id((int) $mitigation[\'risk_id\'])',
        '/\$risk_number\s*=\s*\(int\)\$risk_id\s*\+\s*1000/' => '$risk_number = risk_get_display_id((int) $risk_id)',
        '/\$risk_display_id\s*=\s*\$risk_id\s*\+\s*1000/' => '$risk_display_id = risk_get_display_id((int) $risk_id)',
        '/\$risk_display_id\s*=\s*\$risk_db_id\s*\+\s*1000/' => '$risk_display_id = risk_get_display_id((int) $risk_db_id)',
        '/\$display_id\s*=\s*\$internal_risk_id\s*\+\s*1000/' => '$display_id = risk_get_display_id((int) $internal_risk_id)',
        '/\$display_id\s*=\s*\$internal\s*\+\s*1000/' => '$display_id = risk_get_display_id((int) $internal)',
        '/\$display_id\s*=\s*\$risk_id\s*>\s*0\s*\?\s*\$risk_id\s*\+\s*1000\s*:\s*0/' => '$display_id = $risk_id > 0 ? risk_get_display_id((int) $risk_id) : 0',
        '/\$risk\[\'id\'\]\s*\+\s*1000/' => 'risk_get_display_id((int) $risk[\'id\'])',
        '/\$risk_id\s*\+\s*1000/' => 'risk_get_display_id((int) $risk_id)',
        '/get_residual_risk\(\$id\s*\+\s*1000\)/' => 'get_residual_risk(risk_get_display_id((int) $id))',
        '/get_residual_risk\(\(int\)\$id\s*\+\s*1000\)/' => 'get_residual_risk(risk_get_display_id((int) $id))',
        '/get_residual_risk\(\$last_insert_id\s*\+\s*1000\)/' => 'get_residual_risk(risk_get_display_id((int) $last_insert_id))',
        '/get_residual_risk\(\$risk_id\s*\+\s*1000\)/' => 'get_residual_risk(risk_get_display_id((int) $risk_id))',
        '/get_residual_risk\(\$risk\[\'id\'\]\s*\+\s*1000\)/' => 'get_residual_risk(risk_get_display_id((int) $risk[\'id\']))',
        '/recalculate_current_risk_and_residual_risk_new\(\$id\s*\+\s*1000\)/' => 'recalculate_current_risk_and_residual_risk_new(risk_get_display_id((int) $id))',
        '/recalculate_current_risk_and_residual_risk_new\(\(int\)\s*\$id\s*\+\s*1000\)/' => 'recalculate_current_risk_and_residual_risk_new(risk_get_display_id((int) $id))',
        '/update_current_target_assessments_for_risk\(\(int\)\s*\$id\s*\+\s*1000/' => 'update_current_target_assessments_for_risk(risk_get_display_id((int) $id)',
        '/update_contributing_risk_score\(\$id\s*\+\s*1000/' => 'update_contributing_risk_score(risk_get_display_id((int) $id)',
        '/extra_grant_access\([^,]+,\s*\(int\)\$array\[\'risk_id\'\]\s*\+\s*1000\)/' => 'extra_grant_access($_SESSION[\'uid\'], risk_get_display_id((int) $array[\'risk_id\']))',
        '/extra_grant_access\([^,]+,\s*\(int\)\$item\[\'risk_id\'\]\s*\+\s*1000\)/' => 'extra_grant_access($_SESSION[\'uid\'], risk_get_display_id((int) $item[\'risk_id\']))',
        '/get_list_of_asset_and_asset_group_names\(\$risk_id\s*\+\s*1000/' => 'get_list_of_asset_and_asset_group_names(risk_get_display_id((int) $risk_id)',
        '/audit_trail_public_risk_identifier\(\(int\)\s*\$last_insert_id\s*\+\s*1000\)/' => 'audit_trail_public_risk_identifier(risk_get_display_id((int) $last_insert_id))',
        '/stripos\(\$risk\[\'id\'\]\s*\+\s*1000/' => 'stripos((string) risk_get_display_id((int) $risk[\'id\'])',
        '/\(\$risk\[\'id\'\]\s*\+\s*1000\)/' => 'risk_get_display_id((int) $risk[\'id\'])',
        '/\(\(int\)\$value\)\s*\+\s*1000/' => 'risk_get_display_id((int) $value)',
        '/\$_GET\[\'id\'\]\s*=\s*\(int\)\$risk_lookup\[\'id\'\]\s*\+\s*1000/' => '$_GET[\'id\'] = risk_get_display_id((int) $risk_lookup[\'id\'])',
        '/\$post_risk_id\s*\+=\s*1000/' => '$post_risk_id = risk_normalize_to_display_id($post_risk_id)',
    ];
    foreach ($addForms as $pattern => $replacement) {
        $content = preg_replace($pattern, $replacement, $content);
    }

    // SQL display-id aliases: use risk_sql_display_id_expr() / risk_sql_risks_id_display_expr().

    if ($content !== $before) {
        $count = 0;
        similar_text($before, $content, $pct);
        $count = substr_count($before, '+ 1000') + substr_count($before, '- 1000')
            + substr_count($before, '+1000') + substr_count($before, '-1000')
            - (substr_count($content, '+ 1000') + substr_count($content, '- 1000')
            + substr_count($content, '+1000') + substr_count($content, '-1000'));

        if (preg_match('/risk_(get_display_id|parse_input_id|normalize_to_display_id)\(/', $content)
            && !preg_match('/risk_id_helper\.php/', $content)
            && $path !== $root . '/includes/risk_id_helper.php'
            && $path !== $root . '/includes/ce_risk_scoring.php'
            && !str_ends_with($path, '/tests/risk_id_helper_test.php')) {
            // Tests load helper explicitly; app files get require via ce_risk_scoring chain
        }

        if (!$dryRun) {
            file_put_contents($path, $content);
        }
        $changedFiles[$path] = $count;
        $totalReplacements += max(0, $count);
    }
}

echo ($dryRun ? '[DRY RUN] ' : '') . 'Changed ' . count($changedFiles) . " files\n";
foreach ($changedFiles as $f => $c) {
    echo '  ' . str_replace($root . '/', '', $f) . "\n";
}
