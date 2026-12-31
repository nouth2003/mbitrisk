<?php

declare(strict_types=1);

require_once __DIR__ . '/ce_p7_suggestion_catalog.php';
require_once __DIR__ . '/ce_compute_ce.php';

const CE_P7_GHOST_CONTROL_ID_BASE = 2000000000;
const CE_P7_CE_MAX = 0.90;

/**
 * @return array<string, mixed>|false
 */
function ce_p7_load_risk_context(int $risk_display_id)
{
    if (!function_exists('ce_guard_wrap')) {
        require_once realpath(__DIR__ . '/ce_guard.php');
    }

    return ce_guard_wrap(
        'ce_p7_load_risk_context',
        static fn () => ce_p7_load_risk_context_compute($risk_display_id),
        [$risk_display_id],
        CE_PROFILER_TAG_P7
    );
}

/**
 * @return array<string, mixed>|false
 */
function ce_p7_load_risk_context_compute(int $risk_display_id)
{
    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('ce_assistant_load_risk_context')) {
        require_once __DIR__ . '/ce_risk_assistant.php';
    }
    if (!function_exists('ce_recommendations_load_context')) {
        require_once __DIR__ . '/ce_control_recommendations.php';
    }

    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return false;
    }

    $internal = (int) ($scores['internal_id'] ?? 0);
    $assistant = ce_assistant_load_risk_context($internal);
    $rec = ce_recommendations_load_context($risk_display_id);
    if ($rec === false) {
        return false;
    }

    $risk = function_exists('get_risk_by_id') ? get_risk_by_id($risk_display_id) : null;
    $text_blob = ce_p7_risk_text_blob($risk, $scores);

    $proposal_ids = [];
    if (function_exists('ce_proposal_list_for_risk')) {
        require_once __DIR__ . '/control_proposal_engine.php';
        foreach (ce_proposal_list_for_risk($risk_display_id) as $p) {
            $proposal_ids[] = (int) ($p['id'] ?? 0);
        }
    }

    return [
        'risk_display_id' => $risk_display_id,
        'internal_risk_id' => $internal,
        'scores' => $scores,
        'classic_l' => (int) ($scores['inherent']['L'] ?? 1),
        'classic_i' => (int) ($scores['inherent']['I'] ?? 1),
        'current_ce_l' => (float) (($scores['audit']['CE_current_L'] ?? 0)),
        'current_ce_i' => (float) (($scores['audit']['CE_current_I'] ?? 0)),
        'current_control_ids' => array_map('intval', $rec['control_ids'] ?? []),
        'planned_control_ids' => array_values(array_unique(array_map(
            static fn ($r) => (int) ($r['control_id'] ?? 0),
            (array) ($rec['planned_controls'] ?? [])
        ))),
        'proposal_ids' => $proposal_ids,
        'category' => (string) ($assistant['category'] ?? ''),
        'technology' => (string) ($assistant['technology'] ?? ''),
        'asset_type' => (string) ($assistant['asset_type'] ?? ''),
        'cia' => (array) ($assistant['cia'] ?? ['C' => 0, 'I' => 0, 'A' => 0]),
        'text_blob' => $text_blob,
        'low_maturity' => ce_p7_detect_low_maturity($rec),
    ];
}

/**
 * @param array<string, mixed>|null $risk
 * @param array<string, mixed> $scores
 */
function ce_p7_risk_text_blob(?array $risk, array $scores): string
{
    $parts = [];
    if (is_array($risk)) {
        foreach (['subject', 'assessment', 'notes'] as $field) {
            $val = trim((string) ($risk[$field] ?? ''));
            if ($val !== '' && function_exists('try_decrypt')) {
                $val = trim((string) try_decrypt($val));
            }
            if ($val !== '') {
                $parts[] = strtolower($val);
            }
        }
    }
    $parts[] = strtolower((string) ($scores['explain_narrative']['narrative'] ?? ''));

    return implode(' ', $parts);
}

/**
 * @param array<string, mixed> $rec
 */
function ce_p7_detect_low_maturity(array $rec): bool
{
    foreach ((array) ($rec['current_controls'] ?? []) as $row) {
        if ((float) ($row['effectiveness_likelihood'] ?? 0) < 0.25
            && (float) ($row['effectiveness_impact'] ?? 0) < 0.25
        ) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $pattern
 * @param array<string, mixed> $ctx
 */
function ce_p7_match_score(array $pattern, array $ctx): int
{
    $blob = (string) ($ctx['text_blob'] ?? '');
    $asset = strtolower((string) (($ctx['asset_type'] ?? '') . ' ' . ($ctx['category'] ?? '') . ' ' . ($ctx['technology'] ?? '')));

    $asset_match = 0;
    foreach ((array) ($pattern['asset_keywords'] ?? []) as $kw) {
        $kw = strtolower((string) $kw);
        if ($kw !== '' && ($asset !== '' && str_contains($asset, $kw))) {
            $asset_match = min(2, $asset_match + 1);
        }
    }

    $threat_match = ce_p7_keyword_hits($blob, (array) ($pattern['threat_keywords'] ?? []), 3);
    $vuln_match = ce_p7_keyword_hits($blob, (array) ($pattern['vulnerability_keywords'] ?? []), 3);

    $cia = (array) ($ctx['cia'] ?? []);
    $cia_match = 0;
    foreach (['C', 'I', 'A'] as $axis) {
        $w = (int) (($pattern['cia_weights'][$axis] ?? 0));
        if ($w > 0 && (int) ($cia[$axis] ?? 0) >= 3) {
            $cia_match = min(2, $cia_match + 1);
        }
    }

    return $asset_match + $threat_match + $vuln_match + $cia_match;
}

/**
 * @param string[] $keywords
 */
function ce_p7_keyword_hits(string $blob, array $keywords, int $max): int
{
    $hits = 0;
    foreach ($keywords as $kw) {
        $kw = strtolower(trim((string) $kw));
        if ($kw !== '' && str_contains($blob, $kw)) {
            $hits++;
        }
    }

    return min($max, $hits);
}

/**
 * Deterministic CE in realistic bands (fractions 0–1).
 *
 * @param array<string, mixed> $pattern
 * @param array<string, mixed> $ctx
 * @return array{ce_l: float, ce_i: float}
 */
function ce_p7_suggest_ce_for_pattern(array $pattern, array $ctx): array
{
    $type = (string) ($pattern['control_type'] ?? 'preventive');
    $bands = [
        'preventive' => ['l' => [0.40, 0.70], 'i' => [0.00, 0.20]],
        'detective' => ['l' => [0.20, 0.50], 'i' => [0.00, 0.30]],
        'corrective' => ['l' => [0.00, 0.30], 'i' => [0.40, 0.80]],
    ];
    $band = $bands[$type] ?? $bands['preventive'];

    $seed = (int) sprintf('%u', crc32(
        (string) ($pattern['pattern_id'] ?? '') . '|' . (int) ($ctx['risk_display_id'] ?? 0)
    ));
    $ce_l = ce_p7_band_pick($band['l'][0], $band['l'][1], $seed);
    $ce_i = ce_p7_band_pick($band['i'][0], $band['i'][1], $seed >> 8);

    $iso = ce_iso_control_get((string) ($pattern['iso_ref'] ?? ''));
    if ($iso !== null) {
        $ce_l = max($ce_l, (float) ($iso['default_CE_L'] ?? 0));
        $ce_i = max($ce_i, (float) ($iso['default_CE_I'] ?? 0));
    }

    $adjust = (array) ($pattern['ce_adjust'] ?? []);
    $ce_l += (float) ($adjust['ce_l_bonus'] ?? 0);
    $ce_i += (float) ($adjust['ce_i_bonus'] ?? 0);

    if (!empty($ctx['low_maturity'])) {
        $ce_l *= 0.8;
        $ce_i *= 0.8;
    }

    return [
        'ce_l' => min(CE_P7_CE_MAX, max(0.0, round($ce_l, 4))),
        'ce_i' => min(CE_P7_CE_MAX, max(0.0, round($ce_i, 4))),
    ];
}

function ce_p7_band_pick(float $min, float $max, int $seed): float
{
    if ($max <= $min) {
        return $min;
    }
    $slot = ($seed % 1000) / 1000.0;

    return $min + ($max - $min) * $slot;
}

function ce_p7_ghost_control_id(string $pattern_id): int
{
    return CE_P7_GHOST_CONTROL_ID_BASE + (int) (crc32($pattern_id) % 900000);
}

function ce_p7_is_ghost_control_id(int $control_id): bool
{
    return $control_id >= CE_P7_GHOST_CONTROL_ID_BASE && $control_id < CE_P7_GHOST_CONTROL_ID_BASE + 1000000;
}

/**
 * @param array<string, mixed> $pattern
 */
function ce_p7_resolve_library_control_id(array $pattern): int
{
    $name = strtolower(trim((string) ($pattern['name'] ?? '')));
    if ($name === '' || !function_exists('table_exists') || !table_exists('framework_controls')) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT id FROM framework_controls
         WHERE deleted = 0 AND (LOWER(short_name) LIKE :n OR LOWER(long_name) LIKE :n2)
         ORDER BY id ASC LIMIT 1"
    );
    $like = '%' . substr($name, 0, 40) . '%';
    $stmt->bindValue(':n', $like);
    $stmt->bindValue(':n2', $like);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row !== false ? (int) ($row['id'] ?? 0) : 0;
}

/**
 * @param array<string, mixed> $ctx
 * @param array<string, string>|null $enabled_pattern_ids null = all on; [] = all off; map = subset
 * @return array<string, mixed>
 */
function ce_p7_suggest_controls(array $ctx, ?array $enabled_pattern_ids = null): array
{
    $threshold = CE_P7_MATCH_THRESHOLD_DEFAULT;
    if (function_exists('get_setting')) {
        $raw = get_setting('ce_p7_match_threshold');
        if ($raw !== '' && is_numeric($raw)) {
            $threshold = max(1, (int) $raw);
        }
    }

    $exclude = array_flip(array_merge(
        array_map('intval', (array) ($ctx['current_control_ids'] ?? [])),
        array_map('intval', (array) ($ctx['planned_control_ids'] ?? []))
    ));

    $seen_domains = [];
    $candidates = [];

    foreach (ce_p7_catalog_patterns() as $pattern) {
        $pid = (string) ($pattern['pattern_id'] ?? '');
        if ($pid === '') {
            continue;
        }

        $match = ce_p7_match_score($pattern, $ctx);
        if ($match < $threshold) {
            continue;
        }

        $library_id = ce_p7_resolve_library_control_id($pattern);
        if ($library_id > 0 && isset($exclude[$library_id])) {
            continue;
        }

        $domain_key = implode('|', (array) ($pattern['domains'] ?? []));
        if ($domain_key !== '' && isset($seen_domains[$domain_key])) {
            continue;
        }
        if ($domain_key !== '') {
            $seen_domains[$domain_key] = true;
        }

        $ce = ce_p7_suggest_ce_for_pattern($pattern, $ctx);
        $ghost_id = $library_id > 0 ? $library_id : ce_p7_ghost_control_id($pid);
        $confidence = min(100, round(($match / 10) * 100, 1));

        $reasoning = sprintf(
            'Matched %s (score %d): %s control for %s.',
            (string) ($pattern['framework_ref'] ?? $pattern['iso_ref'] ?? ''),
            $match,
            (string) ($pattern['control_type'] ?? 'control'),
            implode(', ', (array) ($pattern['domains'] ?? []))
        );

        $state = 'suggested';
        if ($library_id > 0 && in_array($library_id, (array) ($ctx['planned_control_ids'] ?? []), true)) {
            $state = 'planned';
        }

        $candidates[] = [
            'pattern_id' => $pid,
            'control_id' => $ghost_id,
            'library_control_id' => $library_id > 0 ? $library_id : null,
            'name' => (string) ($pattern['name'] ?? ''),
            'framework' => (string) ($pattern['framework'] ?? 'INTERNAL'),
            'framework_ref' => (string) ($pattern['framework_ref'] ?? ''),
            'control_type' => (string) ($pattern['control_type'] ?? 'preventive'),
            'primary_effect' => (string) ($pattern['primary_effect'] ?? 'likelihood_reduction'),
            'domains' => (array) ($pattern['domains'] ?? []),
            'ce_l_suggested' => $ce['ce_l'],
            'ce_i_suggested' => $ce['ce_i'],
            'ce_l_pct' => (int) round($ce['ce_l'] * 100),
            'ce_i_pct' => (int) round($ce['ce_i'] * 100),
            'confidence_score' => $confidence,
            'match_score' => $match,
            'reasoning' => $reasoning,
            'state' => $state,
            'is_ghost' => $library_id <= 0,
            'enabled' => $enabled_pattern_ids === null || isset($enabled_pattern_ids[$pid]),
        ];
    }

    usort($candidates, static fn ($a, $b) => ($b['match_score'] ?? 0) <=> ($a['match_score'] ?? 0));

    $active = array_values(array_filter($candidates, static fn ($c) => !empty($c['enabled'])));

    return [
        'suggested_controls' => $candidates,
        'active_suggestions' => $active,
        'aggregated_projection' => ce_p7_aggregate_projection($ctx, $active),
        'explain' => ce_p7_build_explain($ctx, $active, $threshold),
    ];
}

/**
 * @param array<int, array<string, mixed>> $active
 * @return array<string, mixed>
 */
function ce_p7_aggregate_projection(array $ctx, array $active): array
{
    $ce_opts = [
        'mode' => CE_COMPUTE_MODE_P7_PROJECTION,
        'context' => CE_COMPUTE_CONTEXT_SIMULATION,
        'layer' => 'P7',
    ];
    $ce_l_total = (float) ce_compute_ce($active, 'likelihood', $ce_opts);
    $ce_i_total = (float) ce_compute_ce($active, 'impact', $ce_opts);

    $classic_l = (int) ($ctx['classic_l'] ?? 1);
    $classic_i = (int) ($ctx['classic_i'] ?? 1);

    if (!function_exists('ce_risk_simulate_from_ce_fractions')) {
        require_once __DIR__ . '/ce_risk_simulation.php';
    }

    $current_score = (int) round((float) (($ctx['scores']['current']['score_display'] ?? $ctx['scores']['current']['score'] ?? 0)));
    $sim = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, $ce_l_total, $ce_i_total);
    $estimated = (int) ($sim['score'] ?? 0);

    return [
        'ce_l_total' => round($ce_l_total, 4),
        'ce_i_total' => round($ce_i_total, 4),
        'ce_l_total_pct' => (int) round($ce_l_total * 100),
        'ce_i_total_pct' => (int) round($ce_i_total * 100),
        'estimated_target_risk' => $estimated,
        'current_risk' => $current_score,
        'delta_risk' => max(0, $current_score - $estimated),
    ];
}

/**
 * @param array<int, array<string, mixed>> $active
 * @return array<string, mixed>
 */
function ce_p7_build_explain(array $ctx, array $active, int $threshold): array
{
    $why_selected = [];
    $why_ce = [];
    foreach ($active as $row) {
        $why_selected[] = (string) ($row['reasoning'] ?? '');
        $why_ce[] = sprintf(
            '%s: CE L %d%%, CE I %d%% (%s).',
            (string) ($row['name'] ?? ''),
            (int) ($row['ce_l_pct'] ?? 0),
            (int) ($row['ce_i_pct'] ?? 0),
            (string) ($row['control_type'] ?? '')
        );
    }

    return [
        'why_selected' => $why_selected,
        'why_ce_values' => $why_ce,
        'mapping_summary' => sprintf(
            '%d control(s) matched context (threshold ≥ %d). Decision support only — review before adopting.',
            count($active),
            $threshold
        ),
    ];
}

/**
 * Main entry — full P7 payload for a risk.
 *
 * @param array<int, string>|null $enabled_pattern_ids
 * @return array<string, mixed>|false
 */
function ce_p7_suggest_for_risk(int $risk_display_id, ?array $enabled_pattern_ids = null)
{
    $ctx = ce_p7_load_risk_context($risk_display_id);
    if ($ctx === false) {
        return false;
    }

    $enabled_map = null;
    if ($enabled_pattern_ids !== null) {
        $enabled_map = [];
        foreach ($enabled_pattern_ids as $pid) {
            $enabled_map[(string) $pid] = '1';
        }
    }

    $result = ce_p7_suggest_controls($ctx, $enabled_map);
    $result['risk_id'] = $risk_display_id;

    return $result;
}

/**
 * Ghost control rows for P6 / P6.1b simulation merge.
 *
 * @param array<int, array<string, mixed>> $active_suggestions
 * @return array<int, array<string, mixed>>
 */
function ce_p7_ghost_planned_rows(array $active_suggestions): array
{
    $rows = [];
    foreach ($active_suggestions as $s) {
        if (empty($s['enabled'])) {
            continue;
        }
        $cid = (int) ($s['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $rows[] = [
            'control_id' => $cid,
            'short_name' => (string) ($s['name'] ?? ''),
            'title' => (string) ($s['name'] ?? ''),
            'effectiveness_likelihood' => (float) ($s['ce_l_suggested'] ?? 0),
            'effectiveness_impact' => (float) ($s['ce_i_suggested'] ?? 0),
            'ce_likelihood' => (float) ($s['ce_l_suggested'] ?? 0),
            'ce_impact' => (float) ($s['ce_i_suggested'] ?? 0),
            'status' => 'planned',
            'is_ghost_suggestion' => true,
            'p7_pattern_id' => (string) ($s['pattern_id'] ?? ''),
            'source' => 'p7_suggested',
        ];
    }

    return $rows;
}

/**
 * Merge ghost suggestions into planned controls for preview.
 *
 * @param array<int, array<string, mixed>> $planned
 * @param array<int, array<string, mixed>> $ghost_rows
 * @return array<int, array<string, mixed>>
 */
function ce_p7_merge_ghost_into_planned(array $planned, array $ghost_rows): array
{
    if ($ghost_rows === []) {
        return $planned;
    }

    $ids = [];
    foreach ($planned as $r) {
        $ids[(int) ($r['control_id'] ?? 0)] = true;
    }
    foreach ($ghost_rows as $g) {
        $cid = (int) ($g['control_id'] ?? 0);
        if ($cid > 0 && !isset($ids[$cid])) {
            $planned[] = $g;
            $ids[$cid] = true;
        }
    }

    return $planned;
}

/**
 * Compare baseline target vs target with enabled ghost suggestions (P6 / P6.1b hook).
 *
 * @param array<int, array<string, mixed>> $ghost_rows
 * @return array<string, mixed>|false
 */
function ce_p7_simulate_ghost_impact(int $risk_display_id, array $ghost_rows)
{
    if ($ghost_rows === []) {
        return false;
    }

    if (!function_exists('ce_event_pipeline_cache_read_enabled')) {
        require_once __DIR__ . '/ce_event_state_cache.php';
    }
    if (!function_exists('ce_simulate_event_projection')) {
        require_once __DIR__ . '/ce_incremental_state_update.php';
    }
    if (ce_event_pipeline_cache_read_enabled()) {
        $cache = ce_cache_risk_state_get($risk_display_id);
        $scores = ce_cache_try_build_scores_from_state($risk_display_id);
        if ($cache !== null && (int) ($cache['dirty_flag'] ?? 1) === 0 && $scores !== false) {
            $baseline = [
                'ce_current_l' => (float) ($cache['ce_current_l'] ?? 0),
                'ce_current_i' => (float) ($cache['ce_current_i'] ?? 0),
                'ce_target_l' => (float) ($cache['ce_target_l'] ?? 0),
                'ce_target_i' => (float) ($cache['ce_target_i'] ?? 0),
            ];
            $proj = ce_simulate_event_projection($baseline, $ghost_rows);
            $classic_l = (int) ($scores['inherent']['L'] ?? 1);
            $classic_i = (int) ($scores['inherent']['I'] ?? 1);
            $baseline_sim = ce_risk_simulate_from_ce_fractions(
                $classic_l,
                $classic_i,
                (float) $proj['baseline_target_l'],
                (float) $proj['baseline_target_i']
            );
            $with_ghost_sim = ce_risk_simulate_from_ce_fractions(
                $classic_l,
                $classic_i,
                (float) $proj['projected_target_l'],
                (float) $proj['projected_target_i']
            );

            return [
                'baseline_target_score' => (int) ($baseline_sim['score'] ?? 0),
                'target_score_with_ghosts' => (int) ($with_ghost_sim['score'] ?? 0),
                'delta_risk' => max(0, (int) ($baseline_sim['score'] ?? 0) - (int) ($with_ghost_sim['score'] ?? 0)),
                'ce_target_L_with_ghosts' => round((float) $proj['projected_target_l'], 4),
                'ce_target_I_with_ghosts' => round((float) $proj['projected_target_i'], 4),
                'ghost_count' => count($ghost_rows),
                'planned_with_ghosts' => count($ghost_rows),
                'simulation_mode' => 'event_projection',
            ];
        }
    }

    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('ce_target_planning_resolve_target_ce')) {
        require_once __DIR__ . '/ce_risk_target_planning.php';
    }
    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return false;
    }

    $resolved = ce_target_planning_resolve_target_ce($risk_display_id);
    if ($resolved === false) {
        return false;
    }

    $internal = (int) ($scores['internal_id'] ?? 0);
    $baseline_l = (float) $resolved['ce_target_L'];
    $baseline_i = (float) $resolved['ce_target_I'];

    $loaded = ce_load_control_effectiveness($internal);
    $current_controls = (array) ($loaded['current'] ?? []);
    $planned_controls = ce_p7_merge_ghost_into_planned((array) ($resolved['planned_controls'] ?? []), $ghost_rows);

    if (function_exists('ce_p5_filter_target_only_rows')) {
        require_once __DIR__ . '/ce_risk_controls_engine.php';
        $planned_controls = ce_p5_filter_target_only_rows($current_controls, $planned_controls);
    }

    // Phase 4: ghost Target CE via unified pipeline (same structure as Target/Current).
    if (function_exists('ce_p5_target_calculation_mode')) {
        ce_p5_target_calculation_mode();
    }
    if (!function_exists('compute_ce_pipeline_simulation')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    $ghost_pipe = compute_ce_pipeline_simulation($planned_controls);
    $ce_target_l = (float) $ghost_pipe['CE_L'];
    $ce_target_i = (float) $ghost_pipe['CE_I'];

    $classic_l = (int) ($scores['inherent']['L'] ?? 1);
    $classic_i = (int) ($scores['inherent']['I'] ?? 1);
    $baseline_sim = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, $baseline_l, $baseline_i);
    $with_ghost_sim = ce_risk_simulate_from_ce_fractions($classic_l, $classic_i, $ce_target_l, $ce_target_i);

    return [
        'baseline_target_score' => (int) ($baseline_sim['score'] ?? 0),
        'target_score_with_ghosts' => (int) ($with_ghost_sim['score'] ?? 0),
        'delta_risk' => max(0, (int) ($baseline_sim['score'] ?? 0) - (int) ($with_ghost_sim['score'] ?? 0)),
        'ce_target_L_with_ghosts' => round($ce_target_l, 4),
        'ce_target_I_with_ghosts' => round($ce_target_i, 4),
        'ghost_count' => count($ghost_rows),
        'planned_with_ghosts' => count($planned_controls),
    ];
}

/**
 * Rank P7 suggestions by marginal ΔCE / cost (P6.2c integration).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $suggestions
 * @return array<int, array<string, mixed>>
 */
function ce_p7_rank_suggestions_by_marginal_ce(array $current_controls, array $suggestions, float $default_cost = 1.0): array
{
    if ($suggestions === []) {
        return [];
    }
    if (!function_exists('ce_optimize_controls_incremental')) {
        require_once __DIR__ . '/ce_optimization_engine.php';
    }

    $candidates = [];
    foreach ($suggestions as $i => $s) {
        if (!is_array($s)) {
            continue;
        }
        $gid = (int) ($s['ghost_control_id'] ?? $s['control_id'] ?? (CE_P7_GHOST_CONTROL_ID_BASE + $i + 1));
        $ce_l = (float) ($s['ce_l_suggested'] ?? $s['ce_l'] ?? 0);
        $ce_i = (float) ($s['ce_i_suggested'] ?? $s['ce_i'] ?? 0);
        $candidates[] = [
            'control_id' => $gid,
            'effectiveness_likelihood' => $ce_l,
            'effectiveness_impact' => $ce_i,
            'cost' => (float) ($s['cost'] ?? $s['implementation_cost'] ?? $default_cost),
            'category' => (string) ($s['category'] ?? $s['type'] ?? 'preventive'),
            'pattern_id' => (string) ($s['pattern_id'] ?? ''),
        ];
    }

    $ranked = ce_optimize_controls_incremental([
        'mode' => 'ranking',
        'current_controls' => $current_controls,
        'candidate_controls' => $candidates,
    ]);

    $order = [];
    foreach ($ranked['selected_controls'] ?? [] as $row) {
        $order[(int) ($row['control_id'] ?? 0)] = (int) ($row['rank'] ?? 0);
    }

    usort($suggestions, static function (array $a, array $b) use ($order, $default_cost): int {
        $ida = (int) ($a['ghost_control_id'] ?? $a['control_id'] ?? 0);
        $idb = (int) ($b['ghost_control_id'] ?? $b['control_id'] ?? 0);
        $ra = $order[$ida] ?? PHP_INT_MAX;
        $rb = $order[$idb] ?? PHP_INT_MAX;
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }

        return $ida <=> $idb;
    });

    return $suggestions;
}
