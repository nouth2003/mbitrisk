<?php

declare(strict_types=1);

/**
 * P1 — Unified Control Recommendations panel (Ranked | Library | AI Suggestions).
 */

require_once realpath(__DIR__ . '/ce_ui_feature_flags.php');
require_once realpath(__DIR__ . '/../ce_control_library_db.php');

/**
 * @return array<string, mixed>|false
 */
function ce_get_recommended_controls(int $risk_id)
{
    if ($risk_id <= 0) {
        return false;
    }
    if (!function_exists('ce_get_control_recommendations')) {
        $rec = realpath(__DIR__ . '/../ce_control_recommendations.php');
        if ($rec !== false) {
            require_once $rec;
        }
    }
    if (!function_exists('ce_get_control_recommendations')) {
        return false;
    }

    return ce_get_control_recommendations($risk_id, null);
}

/**
 * Shared dataset for Ranked + Library + AI tabs (single DB-driven fetch).
 *
 * @param array<string, mixed> $options
 * @return array{
 *   ranked: array<int, array<string, mixed>>,
 *   library: array<int, array<string, mixed>>,
 *   recommendation: array<string, mixed>,
 *   ai_input: array<int, array<string, mixed>>
 * }
 */
function ce_get_unified_controls_dataset(int $risk_id, array $options = []): array
{
    $library_limit = (int) ($options['library_limit'] ?? $options['limit'] ?? 12);
    $library_raw = ce_get_control_library($risk_id, array_merge($options, [
        'library_limit' => $library_limit,
        'min_score' => (float) ($options['min_score'] ?? 0.0),
    ]));
    $library = ce_deduplicate_controls($library_raw);

    // Ranked tab = scored library recommendations (no static catalog / CE maturity mix-in).
    $ranked = $library;
    $ai_input = ce_control_library_ai_input_from_top($library);

    return [
        'ranked' => $ranked,
        'library' => $library,
        'recommendation' => [
            'recommended_controls' => $library,
            'recommended_control_ids' => array_values(array_map(
                static fn (array $c) => (string) ($c['control_id'] ?? ''),
                $library
            )),
            'source' => 'ce_control_library',
        ],
        'ai_input' => $ai_input,
    ];
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @return array<int, array<string, mixed>>
 */
function ce_deduplicate_controls(array $controls): array
{
    $seen = [];
    $result = [];

    foreach ($controls as $c) {
        if (!is_array($c)) {
            continue;
        }
        $key = ce_control_dedupe_key($c);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $result[] = $c;
    }

    return $result;
}

/**
 * @param array<string, mixed> $control
 */
function ce_control_dedupe_key(array $control): string
{
    $id = $control['control_id'] ?? $control['id'] ?? null;
    if ($id !== null && $id !== '') {
        return 'id:' . (string) $id;
    }

    $name = (string) ($control['control_name'] ?? $control['name'] ?? $control['short_name'] ?? $control['title'] ?? '');

    return 'name:' . ($name !== '' ? $name : md5(json_encode($control, JSON_UNESCAPED_UNICODE)));
}

/**
 * @param array<string, mixed> $item
 * @return array<string, mixed>
 */
function ce_normalize_ai_item(array $item): array
{
    $name = (string) ($item['title'] ?? $item['name'] ?? $item['control_name'] ?? $item['short_name'] ?? '');
    if ($name === '' && isset($item['summary'])) {
        $name = (string) $item['summary'];
    }
    if ($name === '' && isset($item['text'])) {
        $name = is_array($item['text']) ? json_encode($item['text']) : (string) $item['text'];
    }
    if ($name === '') {
        $name = 'AI Suggestion';
    }

    $description = (string) ($item['description'] ?? $item['explain'] ?? $item['mapping_summary'] ?? '');
    $control_id = $item['control_id'] ?? $item['id'] ?? null;

    return [
        'id' => $control_id !== null && $control_id !== '' ? (string) $control_id : md5(json_encode($item, JSON_UNESCAPED_UNICODE)),
        'control_id' => $control_id,
        'name' => $name,
        'description' => $description,
        'source' => (string) ($item['_source'] ?? $item['source'] ?? 'ai'),
        '_raw' => $item,
    ];
}

/**
 * @param array<int, array<string, mixed>> $ranked
 * @return array<int, array<string, mixed>>
 */
function ce_filter_applicable_ranked_controls(array $ranked): array
{
    if (!function_exists('ce_recommendations_has_positive_impact')) {
        $recPhp = realpath(__DIR__ . '/../ce_control_recommendations.php');
        if ($recPhp !== false) {
            require_once $recPhp;
        }
    }

    return array_values(array_filter($ranked, static function ($row): bool {
        if (!is_array($row)) {
            return false;
        }
        if (function_exists('ce_recommendations_has_positive_impact')) {
            return !empty($row['applicable']) && ce_recommendations_has_positive_impact($row);
        }

        return !empty($row['applicable']);
    }));
}

function ce_control_recommendations_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo "
        <style>
            .ce-control-recommendations .ce-control-tabs .nav-link { font-size: 0.85rem; padding: 0.35rem 0.75rem; }
            .ce-control-recommendations .ce-tab-content { padding-top: 0.5rem; }
            .ce-control-recommendations .ce-rec-row { border-bottom: 1px solid #eee; padding: 0.35rem 0; }
            .ce-control-recommendations .ce-rec-row:last-child { border-bottom: 0; }
            .ce-control-recommendations .ce-ai-item { border: 1px solid #e9ecef; border-radius: 0.375rem; padding: 0.5rem 0.65rem; margin-bottom: 0.5rem; }
            .risk-flow-editor-wrap.ce-control-recommendations { margin-top: 0.25rem; margin-bottom: 0; }
        </style>
    ";
}

function ce_control_recommendations_scripts_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo <<<'JS'
<script>
(function () {
    if (window.cePromoteControlBound) {
        return;
    }
    window.cePromoteControlBound = true;
    document.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('.ce-promote-control') : null;
        if (!btn) {
            return;
        }
        e.preventDefault();
        var id = btn.getAttribute('data-id') || '';
        var panel = btn.closest('.ce-control-recommendations');
        if (typeof window.ceControlRecommendationsPromote === 'function') {
            window.ceControlRecommendationsPromote(id, panel);
            return;
        }
        btn.disabled = true;
        btn.textContent = btn.getAttribute('data-added-label') || 'Queued';
    }, false);
})();
</script>
JS;
}

/**
 * @param array<int, array<string, mixed>> $ranked
 */
function ce_render_ranked_controls(int $risk_id, array $ranked, string $empty_msg): void
{
    global $lang, $escaper;

    $max = ce_ui_max_list_items();
    $slice = array_slice($ranked, 0, $max);

    if ($slice === []) {
        echo "<p class='text-muted small mb-0'>" . $escaper->escapeHtml($empty_msg) . '</p>';

        return;
    }

    if (count($ranked) > $max) {
        echo "<p class='text-muted small mb-2'>"
            . $escaper->escapeHtml(sprintf($lang['ShowingFirstNItems'] ?? 'Showing first %d items.', $max))
            . '</p>';
    }

    echo "<div class='table-responsive'><table class='table table-sm mb-0'><thead><tr>"
        . '<th>' . $escaper->escapeHtml($lang['Control'] ?? 'Control') . '</th>'
        . '<th>' . $escaper->escapeHtml($lang['Framework'] ?? 'Framework') . '</th>'
        . '<th>' . $escaper->escapeHtml($lang['Domain'] ?? 'Domain') . '</th>'
        . '<th class="text-end">' . $escaper->escapeHtml($lang['Score'] ?? 'Score') . '</th>'
        . '</tr></thead><tbody>';

    foreach ($slice as $row) {
        $control_id = (string) ($row['control_id'] ?? '');
        $title = (string) ($row['title'] ?? $row['name'] ?? '');
        $label = trim($control_id . ($title !== '' ? ' — ' . $title : ''));
        if ($label === '') {
            $label = '#' . (string) ($row['id'] ?? '');
        }
        $framework = (string) ($row['framework'] ?? '');
        $domain = trim((string) ($row['domain'] ?? '') . (!empty($row['control_class']) ? ' / ' . $row['control_class'] : ''));
        $score = isset($row['score']) ? (string) $row['score'] : (isset($row['match_score']) ? (string) $row['match_score'] : '—');
        echo '<tr><td>' . $escaper->escapeHtml($label);
        ce_render_control_explanation_lines($row);
        echo '</td><td>' . $escaper->escapeHtml($framework)
            . '</td><td>' . $escaper->escapeHtml($domain)
            . '</td><td class="text-end">' . $escaper->escapeHtml($score) . '</td></tr>';
    }

    echo '</tbody></table></div>';
}

/**
 * @param array<string, mixed> $ctrl
 */
function ce_render_control_explanation_lines(array $ctrl): void
{
    global $escaper;

    $explanation = (array) ($ctrl['explanation'] ?? []);
    $summary = (array) ($explanation['summary'] ?? []);
    if ($summary === []) {
        return;
    }

    echo "<ul class='list-unstyled small text-muted mb-0 mt-1'>";
    foreach ($summary as $line) {
        $text = trim((string) $line);
        if ($text === '') {
            continue;
        }
        $is_threat = stripos($text, 'Matched') === 0;
        echo '<li' . ($is_threat ? " class='text-primary'" : '') . '>'
            . $escaper->escapeHtml($text) . '</li>';
    }
    echo '</ul>';
}

/**
 * @param array<int, array<string, mixed>> $library
 */
function ce_render_control_library_browser(int $risk_id, array $library, int $display_limit, string $empty_msg): void
{
    global $escaper, $lang;

    $max = min($display_limit, ce_ui_max_list_items());
    $slice = array_slice($library, 0, $max);

    if ($slice === []) {
        echo "<p class='text-muted small mb-0'>" . $escaper->escapeHtml($empty_msg) . '</p>';

        return;
    }

    if (count($library) > $max) {
        echo "<p class='text-muted small mb-2'>"
            . $escaper->escapeHtml(sprintf($lang['ShowingFirstNItems'] ?? 'Showing first %d items.', $max))
            . '</p>';
    }

    echo "<ul class='list-unstyled mb-0 small'>";
    foreach ($slice as $ctrl) {
        $title = (string) ($ctrl['title'] ?? $ctrl['name'] ?? $ctrl['short_name'] ?? '');
        $label = trim((string) ($ctrl['control_id'] ?? '') . ($title !== '' ? ' — ' . $title : ''));
        if ($label === '') {
            $label = '#' . (string) ($ctrl['id'] ?? '');
        }
        $framework = (string) ($ctrl['framework'] ?? $ctrl['source'] ?? '');
        $domain = trim((string) ($ctrl['domain'] ?? ''));
        $control_class = trim((string) ($ctrl['control_class'] ?? ''));
        $meta = trim($framework
            . ($domain !== '' ? ($framework !== '' ? ' / ' : '') . $domain : '')
            . ($control_class !== '' ? ' / ' . $control_class : ''));
        $score = isset($ctrl['score']) ? (string) $ctrl['score'] : '';

        echo "<li class='ce-rec-row'><span class='fw-semibold'>" . $escaper->escapeHtml($label) . '</span>';
        if ($meta !== '') {
            echo " <span class='text-muted'>(" . $escaper->escapeHtml($meta) . ')</span>';
        }
        if ($score !== '') {
            echo " <span class='badge bg-light text-dark border'>score " . $escaper->escapeHtml($score) . '</span>';
        }

        $matched_threats = (array) (($ctrl['explanation']['matched_threats'] ?? []) ?: []);
        if ($matched_threats !== []) {
            echo "<div class='mt-1'>";
            foreach ($matched_threats as $threat) {
                $threat_label = is_array($threat) ? (string) ($threat['name'] ?? '') : (string) $threat;
                if ($threat_label === '') {
                    continue;
                }
                echo "<span class='badge bg-primary-subtle text-primary border me-1'>"
                    . $escaper->escapeHtml($threat_label) . '</span>';
            }
            echo '</div>';
        }

        ce_render_control_explanation_lines($ctrl);

        $cia = (array) ($ctrl['cia'] ?? []);
        if ($cia !== []) {
            $parts = [];
            foreach (['C', 'I', 'A'] as $axis) {
                $level = strtolower((string) ($cia[$axis] ?? ''));
                if ($level === '') {
                    continue;
                }
                $matched = !empty($ctrl['explanation']['cia_match'][$axis]['matched']);
                $parts[] = ($matched ? '✓ ' : '') . $axis . ':' . ucfirst($level);
            }
            if ($parts !== []) {
                echo "<div class='text-muted small'>CIA " . $escaper->escapeHtml(implode(' · ', $parts)) . '</div>';
            }
        }

        if (!empty($ctrl['ai_summary'])) {
            echo "<div class='text-muted small'>" . $escaper->escapeHtml((string) $ctrl['ai_summary']) . '</div>';
        }
        echo '</li>';
    }
    echo '</ul>';
}

/**
 * @param array<string, mixed>|false $scores
 * @param array<int, array<string, mixed>> $ai_input
 */
function ce_render_control_recommendations_ai_tab(int $risk_id, $scores, string $empty_msg, array $ai_input = []): void
{
    global $escaper, $lang;

    if ($ai_input !== []) {
        echo "<ul class='list-unstyled mb-0 small'>";
        foreach ($ai_input as $item) {
            $title = (string) ($item['title'] ?? '');
            $summary = (string) ($item['summary'] ?? '');
            $control_id = (string) ($item['control_id'] ?? '');
            $label = trim($control_id . ($title !== '' ? ' — ' . $title : ''));
            if ($label === '') {
                $label = $lang['AiSuggestion'] ?? 'AI Suggestion';
            }
            echo "<li class='ce-ai-item'><div class='fw-semibold'>" . $escaper->escapeHtml($label) . '</div>';
            if ($summary !== '') {
                echo "<div class='text-muted'>" . $escaper->escapeHtml($summary) . '</div>';
            }
            $threats = (array) ($item['threats'] ?? []);
            if ($threats !== []) {
                echo "<div class='mt-1'>";
                foreach ($threats as $threat) {
                    $name = is_array($threat) ? (string) ($threat['name'] ?? '') : (string) $threat;
                    if ($name === '') {
                        continue;
                    }
                    echo "<span class='badge bg-secondary-subtle text-secondary border me-1'>"
                        . $escaper->escapeHtml($name) . '</span>';
                }
                echo '</div>';
            }
            $summary_lines = (array) (($item['explanation']['summary'] ?? []) ?: []);
            if ($summary_lines !== []) {
                echo "<ul class='list-unstyled small text-muted mb-0 mt-1'>";
                foreach ($summary_lines as $line) {
                    echo '<li>' . $escaper->escapeHtml((string) $line) . '</li>';
                }
                echo '</ul>';
            }
            echo '</li>';
        }
        echo '</ul>';

        return;
    }

    if (!function_exists('ce_render_ai_unified_suggestions_content')) {
        $aiUi = realpath(__DIR__ . '/../ce_ai/ce_risk_decision_panel_ui.php');
        if ($aiUi !== false) {
            require_once $aiUi;
        }
    }

    if (function_exists('ce_render_ai_unified_suggestions_content')) {
        ce_render_ai_unified_suggestions_content($risk_id, $scores);

        return;
    }

    $items = ce_collect_ai_suggestion_items($risk_id, $scores);
    if ($items === []) {
        echo "<p class='text-muted small mb-0'>" . $escaper->escapeHtml($empty_msg) . '</p>';
    }
}

/**
 * @param array<string, mixed>|false $scores
 * @return array<int, array<string, mixed>>
 */
function ce_collect_ai_suggestion_items(int $risk_id, $scores): array
{
    $merged = [];

    if (!function_exists('ce_p7_suggest_for_risk')) {
        $p7File = realpath(__DIR__ . '/../ce_p7_control_suggestion_engine.php');
        if ($p7File !== false) {
            require_once $p7File;
        }
    }
    if (function_exists('ce_p7_suggest_for_risk')) {
        $p7 = ce_p7_suggest_for_risk($risk_id);
        if (is_array($p7)) {
            foreach ((array) ($p7['suggested_controls'] ?? []) as $row) {
                if (is_array($row)) {
                    $merged[] = array_merge($row, ['_source' => 'p7']);
                }
            }
        }
    }

    if ($scores === false && function_exists('get_risk_scores')) {
        $calc = realpath(__DIR__ . '/../risk_calculation.php');
        if ($calc !== false) {
            require_once $calc;
        }
        if (function_exists('get_risk_scores')) {
            $scores = get_risk_scores($risk_id);
        }
    }

    if (is_array($scores)) {
        if (!empty($scores['smart_advice']) && is_array($scores['smart_advice'])) {
            $merged[] = array_merge($scores['smart_advice'], ['_source' => 'assistant']);
        }
        foreach ((array) ($scores['control_recommendations'] ?? []) as $rec) {
            if (is_array($rec)) {
                $merged[] = array_merge($rec, ['_source' => 'assistant']);
            }
        }
    }

    return ce_deduplicate_controls($merged);
}

/**
 * @param array<string, mixed> $ctx mitigation_controls, mitigation_id, mode, library_limit, etc.
 */
function ce_render_control_recommendations_panel(int $risk_id, array $ctx = []): void
{
    global $lang, $escaper;

    if ($risk_id <= 0 || !ce_use_unified_control_recommendations()) {
        return;
    }

    if (!ce_ui_mark_control_recommendations_rendered($risk_id)) {
        return;
    }

    try {
        ce_render_control_recommendations_panel_body($risk_id, $ctx);
    } catch (Throwable $e) {
        if (function_exists('write_debug_log')) {
            write_debug_log('ce_render_control_recommendations_panel failed: ' . $e->getMessage());
        }
    }
}

/**
 * @param array<string, mixed> $ctx
 */
function ce_render_control_recommendations_panel_body(int $risk_id, array $ctx = []): void
{
    global $lang, $escaper;

    ce_control_recommendations_styles_once();
    ce_control_recommendations_scripts_once();

    if (!function_exists('ce_render_risk_flow_editor_panel')) {
        require_once realpath(__DIR__ . '/../ce_mitigation_controls_ui.php');
    }

    $panel_id = 'ce-control-recommendations-' . (int) $risk_id;
    $tabs_id = 'ce-control-tabs-' . (int) $risk_id;
    $title = $lang['ControlRecommendationsPanelTitle'] ?? 'Control Recommendations';
    $tab_ranked = $lang['ControlRecommendationsTabRanked'] ?? 'Ranked';
    $tab_library = $lang['ControlRecommendationsTabLibrary'] ?? 'Library';
    $tab_ai = $lang['ControlRecommendationsTabAi'] ?? 'AI Suggestions';
    $empty_ranked = $lang['RecommendedControlsEmpty'] ?? 'No ranked recommendations for this risk.';
    $empty_library = $lang['ControlLibraryEmpty'] ?? 'No library controls matched this risk context.';
    $empty_ai = $lang['AiSuggestionsUnavailable'] ?? 'No AI suggestions available for this risk.';
    $library_limit = (int) ($ctx['library_limit'] ?? 12);

    $dataset = ce_get_unified_controls_dataset($risk_id, ['library_limit' => $library_limit]);

    // Collapsed by default — same chrome as Implementation Plan / Compliance.
    ce_render_risk_flow_editor_panel(
        'control-recommendations',
        $risk_id,
        $title,
        static function () use (
            $escaper,
            $risk_id,
            $panel_id,
            $tabs_id,
            $tab_ranked,
            $tab_library,
            $tab_ai,
            $empty_ranked,
            $empty_library,
            $empty_ai,
            $library_limit,
            $dataset
        ): void {
            echo "
                <ul class='nav nav-tabs ce-control-tabs mb-2' id='" . $escaper->escapeHtml($tabs_id) . "' role='tablist'>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link active' type='button' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($panel_id) . "-ranked' role='tab'>"
                . $escaper->escapeHtml($tab_ranked) . "</button>
                    </li>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link' type='button' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($panel_id) . "-library' role='tab'>"
                . $escaper->escapeHtml($tab_library) . "</button>
                    </li>
                    <li class='nav-item' role='presentation'>
                        <button class='nav-link' type='button' data-bs-toggle='tab'
                            data-bs-target='#" . $escaper->escapeHtml($panel_id) . "-ai' role='tab'>"
                . $escaper->escapeHtml($tab_ai) . "</button>
                    </li>
                </ul>
                <div class='tab-content ce-tab-content'>
                    <div class='tab-pane fade show active' id='" . $escaper->escapeHtml($panel_id) . "-ranked' role='tabpanel'>
            ";

            ce_render_ranked_controls($risk_id, (array) ($dataset['ranked'] ?? []), $empty_ranked);

            echo "
                    </div>
                    <div class='tab-pane fade' id='" . $escaper->escapeHtml($panel_id) . "-library' role='tabpanel'>
            ";

            ce_render_control_library_browser(
                $risk_id,
                (array) ($dataset['library'] ?? []),
                $library_limit,
                $empty_library
            );

            echo "
                    </div>
                    <div class='tab-pane fade' id='" . $escaper->escapeHtml($panel_id) . "-ai' role='tabpanel'>
            ";

            ce_render_control_recommendations_ai_tab(
                $risk_id,
                false,
                $empty_ai,
                (array) ($dataset['ai_input'] ?? [])
            );

            echo "
                    </div>
                </div>
            ";
        },
        '',
        false,
        'ce-control-recommendations',
        " id='" . $escaper->escapeHtml($panel_id) . "' data-risk-id='" . (int) $risk_id . "'"
    );
}
