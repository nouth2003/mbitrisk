<?php

declare(strict_types=1);

/**
 * P6.6 — Control Reuse Intelligence Engine.
 *
 * Detects similarity between controls/proposals and recommends reuse vs create-new.
 */

const CE_REUSE_THRESHOLD_AUTO = 85;
const CE_REUSE_THRESHOLD_SUGGEST = 60;

const CE_REUSE_WEIGHT_TITLE = 0.40;
const CE_REUSE_WEIGHT_TAGS = 0.20;
const CE_REUSE_WEIGHT_CE = 0.20;
const CE_REUSE_WEIGHT_FRAMEWORK = 0.20;

const CE_REUSE_CE_WARN_DELTA = 0.25;

/** @var string[] */
const CE_REUSE_STOPWORDS = [
    'a', 'an', 'the', 'and', 'or', 'of', 'for', 'to', 'in', 'on', 'at', 'by', 'with',
    'is', 'are', 'was', 'were', 'be', 'been', 'being', 'this', 'that', 'these', 'those',
    'from', 'as', 'it', 'its', 'their', 'our', 'your', 'all', 'any', 'each', 'both',
];

function ce_reuse_tables_ready(): bool
{
    return function_exists('table_exists')
        && table_exists('framework_controls')
        && table_exists('control_proposals');
}

function ce_reuse_cache_ready(): bool
{
    return function_exists('table_exists') && table_exists('control_similarity_cache');
}

/**
 * @param string|string[]|null $tags
 * @return array{normalized_title: string, tokens: string[], tags: string[]}
 */
function ce_reuse_normalize(string $title, $tags = null): array
{
    $tag_list = ce_reuse_normalize_tags($tags);
    $tokens = ce_reuse_tokenize($title);

    foreach ($tag_list as $tag) {
        foreach (ce_reuse_tokenize($tag) as $t) {
            if (!in_array($t, $tokens, true)) {
                $tokens[] = $t;
            }
        }
    }

    return [
        'normalized_title' => implode(' ', $tokens),
        'tokens' => $tokens,
        'tags' => $tag_list,
    ];
}

/**
 * @param string|string[]|null $tags
 * @return string[]
 */
function ce_reuse_normalize_tags($tags): array
{
    if ($tags === null || $tags === '') {
        return [];
    }
    if (is_string($tags)) {
        $decoded = json_decode($tags, true);
        if (is_array($decoded)) {
            $tags = $decoded;
        } else {
            $tags = preg_split('/\s*,\s*/', trim($tags)) ?: [];
        }
    }
    if (!is_array($tags)) {
        return [];
    }

    $out = [];
    foreach ($tags as $tag) {
        $t = strtolower(trim((string) $tag));
        if ($t !== '' && !in_array($t, $out, true)) {
            $out[] = $t;
        }
    }

    return $out;
}

/**
 * @return string[]
 */
function ce_reuse_tokenize(string $text): array
{
    $text = strtolower(trim($text));
    if ($text === '') {
        return [];
    }

    $text = preg_replace('/[^a-z0-9\s]/', ' ', $text) ?? $text;
    $parts = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $tokens = [];

    foreach ($parts as $part) {
        if (strlen($part) < 2 || in_array($part, CE_REUSE_STOPWORDS, true)) {
            continue;
        }
        $stem = ce_reuse_stem_token($part);
        if ($stem !== '' && !in_array($stem, $tokens, true)) {
            $tokens[] = $stem;
        }
    }

    return $tokens;
}

function ce_reuse_stem_token(string $token): string
{
    $suffixes = ['ment', 'tion', 'ions', 'ing', 'ers', 'er', 'ed'];
    foreach ($suffixes as $suffix) {
        if (strlen($token) > strlen($suffix) + 3 && str_ends_with($token, $suffix)) {
            return substr($token, 0, -strlen($suffix));
        }
    }

    return $token;
}

/**
 * Jaccard similarity 0–1.
 *
 * @param string[] $a
 * @param string[] $b
 */
function ce_reuse_jaccard(array $a, array $b): float
{
    if ($a === [] && $b === []) {
        return 1.0;
    }
    if ($a === [] || $b === []) {
        return 0.0;
    }

    $set_a = array_fill_keys($a, true);
    $inter = 0;
    foreach ($b as $item) {
        if (isset($set_a[$item])) {
            $inter++;
        }
    }
    $union = count(array_unique(array_merge($a, $b)));

    return $union > 0 ? $inter / $union : 0.0;
}

/**
 * CE similarity component 0–100.
 */
function ce_reuse_ce_component(float $l1, float $i1, float $l2, float $i2): float
{
    if (function_exists('ce_proposal_normalize_fraction')) {
        $l1 = ce_proposal_normalize_fraction($l1);
        $i1 = ce_proposal_normalize_fraction($i1);
        $l2 = ce_proposal_normalize_fraction($l2);
        $i2 = ce_proposal_normalize_fraction($i2);
    } else {
        $l1 = max(0.0, min(1.0, $l1 > 1.0 ? $l1 / 100.0 : $l1));
        $i1 = max(0.0, min(1.0, $i1 > 1.0 ? $i1 / 100.0 : $i1));
        $l2 = max(0.0, min(1.0, $l2 > 1.0 ? $l2 / 100.0 : $l2));
        $i2 = max(0.0, min(1.0, $i2 > 1.0 ? $i2 / 100.0 : $i2));
    }

    $delta = abs($l1 - $l2) + abs($i1 - $i2);

    return max(0.0, min(100.0, (1.0 - ($delta / 2.0)) * 100.0));
}

/**
 * @param array<string, mixed> $input
 * @param array<string, mixed> $candidate
 * @return array<string, mixed>
 */
function ce_reuse_score(array $input, array $candidate): array
{
    $in_norm = ce_reuse_normalize(
        (string) ($input['title'] ?? ''),
        $input['tags'] ?? []
    );
    $cand_title = (string) ($candidate['title'] ?? $candidate['short_name'] ?? $candidate['long_name'] ?? '');
    $cand_norm = ce_reuse_normalize($cand_title, $candidate['tags'] ?? []);

    $title_sim = ce_reuse_jaccard($in_norm['tokens'], $cand_norm['tokens']) * 100.0;
    $tag_sim = ce_reuse_jaccard($in_norm['tags'], $cand_norm['tags']) * 100.0;

    $ce_sim = ce_reuse_ce_component(
        (float) ($input['ce_l'] ?? $input['ce_likelihood'] ?? 0),
        (float) ($input['ce_i'] ?? $input['ce_impact'] ?? 0),
        (float) ($candidate['ce_l'] ?? $candidate['ce_likelihood'] ?? 0),
        (float) ($candidate['ce_i'] ?? $candidate['ce_impact'] ?? 0)
    );

    $in_fw = array_map('strval', (array) ($input['frameworks'] ?? []));
    $cand_fw = array_map('strval', (array) ($candidate['frameworks'] ?? []));
    $fw_sim = ce_reuse_jaccard($in_fw, $cand_fw) * 100.0;

    $final = round(
        ($title_sim * CE_REUSE_WEIGHT_TITLE)
        + ($tag_sim * CE_REUSE_WEIGHT_TAGS)
        + ($ce_sim * CE_REUSE_WEIGHT_CE)
        + ($fw_sim * CE_REUSE_WEIGHT_FRAMEWORK),
        2
    );

    $ce_delta = abs(
        (function_exists('ce_proposal_normalize_fraction')
            ? ce_proposal_normalize_fraction($input['ce_l'] ?? $input['ce_likelihood'] ?? 0)
            : (float) ($input['ce_l'] ?? 0))
        - (function_exists('ce_proposal_normalize_fraction')
            ? ce_proposal_normalize_fraction($candidate['ce_l'] ?? $candidate['ce_likelihood'] ?? 0)
            : (float) ($candidate['ce_l'] ?? 0))
    ) + abs(
        (function_exists('ce_proposal_normalize_fraction')
            ? ce_proposal_normalize_fraction($input['ce_i'] ?? $input['ce_impact'] ?? 0)
            : (float) ($input['ce_i'] ?? 0))
        - (function_exists('ce_proposal_normalize_fraction')
            ? ce_proposal_normalize_fraction($candidate['ce_i'] ?? $candidate['ce_impact'] ?? 0)
            : (float) ($candidate['ce_i'] ?? 0))
    );

    return [
        'score' => $final,
        'components' => [
            'title' => round($title_sim, 2),
            'tags' => round($tag_sim, 2),
            'ce' => round($ce_sim, 2),
            'framework' => round($fw_sim, 2),
        ],
        'ce_delta' => round($ce_delta, 4),
        'ce_warning' => $ce_delta >= CE_REUSE_CE_WARN_DELTA,
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array<int, array<string, mixed>>
 */
function ce_reuse_find_candidates(array $input): array
{
    if (!ce_reuse_tables_ready() || trim((string) ($input['title'] ?? '')) === '') {
        return [];
    }

    $norm = ce_reuse_normalize((string) $input['title'], $input['tags'] ?? []);
    $keywords = array_values(array_filter($norm['tokens'], static fn ($t) => strlen($t) >= 3));
    if ($keywords === []) {
        $keywords = $norm['tokens'];
    }
    $keywords = array_slice($keywords, 0, 3);

    $exclude_controls = array_map('intval', (array) ($input['exclude_control_ids'] ?? []));
    $exclude_proposals = array_map('intval', (array) ($input['exclude_proposal_ids'] ?? []));
    $limit = max(1, min(20, (int) ($input['limit'] ?? 10)));

    $candidates = [];
    $db = db_open();

    $fc_has_norm = field_exists_in_table('normalized_title', 'framework_controls');
    $fc_has_tags = field_exists_in_table('tags', 'framework_controls');
    $control_cols = 'id, short_name, long_name';
    if ($fc_has_norm) {
        $control_cols .= ', normalized_title';
    }
    if ($fc_has_tags) {
        $control_cols .= ', tags';
    }

    $control_sql = "SELECT {$control_cols}
                    FROM framework_controls
                    WHERE deleted = 0";
    $params = [];
    if ($keywords !== []) {
        $likes = [];
        foreach ($keywords as $i => $kw) {
            $key = ':kw' . $i;
            $likes[] = "(LOWER(short_name) LIKE {$key} OR LOWER(long_name) LIKE {$key}"
                . ($fc_has_norm ? " OR LOWER(normalized_title) LIKE {$key}" : '')
                . ')';
            $params[$key] = '%' . $kw . '%';
        }
        $control_sql .= ' AND (' . implode(' OR ', $likes) . ')';
    }
    $control_sql .= ' LIMIT 80';

    $stmt = $db->prepare($control_sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cid = (int) ($row['id'] ?? 0);
        if ($cid <= 0 || in_array($cid, $exclude_controls, true)) {
            continue;
        }
        $candidates[] = ce_reuse_build_candidate_row('control', $cid, $row, $db);
    }

    if (table_exists('control_proposals')) {
        $cp_has_norm = field_exists_in_table('normalized_title', 'control_proposals');
        $cp_has_tags = field_exists_in_table('tags', 'control_proposals');
        $proposal_cols = 'id, title, ce_likelihood, ce_impact, status';
        if ($cp_has_norm) {
            $proposal_cols .= ', normalized_title';
        }
        if ($cp_has_tags) {
            $proposal_cols .= ', tags';
        }

        $proposal_sql = "SELECT {$proposal_cols}
                         FROM control_proposals
                         WHERE status NOT IN ('rejected', 'promoted')";
        $p_params = [];
        if ($keywords !== []) {
            $likes = [];
            foreach ($keywords as $i => $kw) {
                $key = ':pkw' . $i;
                $likes[] = "(LOWER(title) LIKE {$key}"
                    . ($cp_has_norm ? " OR LOWER(normalized_title) LIKE {$key}" : '')
                    . ')';
                $p_params[$key] = '%' . $kw . '%';
            }
            $proposal_sql .= ' AND (' . implode(' OR ', $likes) . ')';
        }
        $proposal_sql .= ' LIMIT 40';

        $stmt = $db->prepare($proposal_sql);
        foreach ($p_params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pid = (int) ($row['id'] ?? 0);
            if ($pid <= 0 || in_array($pid, $exclude_proposals, true)) {
                continue;
            }
            $candidates[] = ce_reuse_build_candidate_row('proposal', $pid, $row, $db);
        }
    }

    if ($candidates === [] && table_exists('framework_controls')) {
        $stmt = $db->prepare(
            "SELECT {$control_cols}
             FROM framework_controls WHERE deleted = 0 ORDER BY id DESC LIMIT 40"
        );
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cid = (int) ($row['id'] ?? 0);
            if ($cid <= 0 || in_array($cid, $exclude_controls, true)) {
                continue;
            }
            $candidates[] = ce_reuse_build_candidate_row('control', $cid, $row, $db);
        }
    }

    db_close($db);

    $source_hash = ce_reuse_input_hash($input, $norm);
    $scored = [];
    foreach ($candidates as $candidate) {
        $cached = ce_reuse_cache_get($source_hash, (int) $candidate['id'], (string) $candidate['target_type']);
        if ($cached !== null) {
            $candidate['score'] = $cached;
            $candidate['components'] = $candidate['components'] ?? [];
            $candidate['from_cache'] = true;
        } else {
            $breakdown = ce_reuse_score($input, $candidate);
            $candidate['score'] = $breakdown['score'];
            $candidate['components'] = $breakdown['components'];
            $candidate['ce_delta'] = $breakdown['ce_delta'];
            $candidate['ce_warning'] = $breakdown['ce_warning'];
            ce_reuse_cache_put($source_hash, (int) $candidate['id'], (string) $candidate['target_type'], (float) $candidate['score']);
        }
        $scored[] = $candidate;
    }

    usort($scored, static fn ($a, $b) => ($b['score'] ?? 0) <=> ($a['score'] ?? 0));

    return array_slice($scored, 0, $limit);
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function ce_reuse_build_candidate_row(string $type, int $id, array $row, PDO $db): array
{
    $title = $type === 'control'
        ? (string) ($row['short_name'] ?? $row['long_name'] ?? '')
        : (string) ($row['title'] ?? '');

    $frameworks = ce_reuse_framework_ids_for_target($type, $id, $db);

    return [
        'target_type' => $type,
        'kind' => $type,
        'id' => $id,
        'title' => $title,
        'tags' => ce_reuse_normalize_tags($row['tags'] ?? null),
        'ce_l' => $type === 'proposal' ? (float) ($row['ce_likelihood'] ?? 0) : 0.0,
        'ce_i' => $type === 'proposal' ? (float) ($row['ce_impact'] ?? 0) : 0.0,
        'status' => (string) ($row['status'] ?? ''),
        'frameworks' => $frameworks,
    ];
}

/**
 * @return string[]
 */
function ce_reuse_framework_ids_for_target(string $type, int $id, PDO $db): array
{
    if (!table_exists('framework_control_mappings') || $type !== 'control' || $id <= 0) {
        return [];
    }

    $stmt = $db->prepare(
        'SELECT DISTINCT framework FROM framework_control_mappings WHERE control_id = :cid'
    );
    $stmt->bindValue(':cid', $id, PDO::PARAM_INT);
    $stmt->execute();
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fw) {
        $out[] = (string) ($fw['framework'] ?? '');
    }

    return $out;
}

/**
 * @param array<int, array<string, mixed>> $candidates
 * @return array<string, mixed>
 */
function ce_reuse_decide(array $candidates): array
{
    $best = $candidates[0] ?? null;
    $score = (float) ($best['score'] ?? 0);

    if ($best === null || $score < CE_REUSE_THRESHOLD_SUGGEST) {
        return [
            'decision' => 'new',
            'matched_control_id' => null,
            'matched_proposal_id' => null,
            'matched_target_type' => null,
            'score' => round($score, 2),
            'confidence' => 'low',
        ];
    }

    $decision = $score >= CE_REUSE_THRESHOLD_AUTO ? 'reuse' : 'suggest';
    $confidence = $score >= CE_REUSE_THRESHOLD_AUTO ? 'high' : 'medium';

    $matched_control_id = null;
    $matched_proposal_id = null;
    $target_type = (string) ($best['target_type'] ?? $best['kind'] ?? '');
    if ($target_type === 'control') {
        $matched_control_id = (int) ($best['id'] ?? 0);
    } elseif ($target_type === 'proposal') {
        $matched_proposal_id = (int) ($best['id'] ?? 0);
    }

    return [
        'decision' => $decision,
        'matched_control_id' => $matched_control_id > 0 ? $matched_control_id : null,
        'matched_proposal_id' => $matched_proposal_id > 0 ? $matched_proposal_id : null,
        'matched_target_type' => $target_type !== '' ? $target_type : null,
        'score' => round($score, 2),
        'confidence' => $confidence,
        'ce_warning' => !empty($best['ce_warning']),
    ];
}

/**
 * @param array<string, mixed> $input
 * @param array<string, mixed> $decision
 * @param array<int, array<string, mixed>> $candidates
 * @return array<string, mixed>
 */
function ce_reuse_explain(array $input, array $decision, array $candidates): array
{
    global $lang;

    $best = $candidates[0] ?? null;
    $lines = [];
    $title = trim((string) ($input['title'] ?? ''));

    if (($decision['decision'] ?? 'new') === 'new') {
        $lines[] = $lang['ControlReuseExplainNoMatch']
            ?? 'No similar control found — safe to create a new proposal.';
    } elseif ($best !== null) {
        $kind = (string) ($best['target_type'] ?? 'control');
        $id = (int) ($best['id'] ?? 0);
        $score = (float) ($decision['score'] ?? 0);
        if ($kind === 'proposal') {
            $lines[] = sprintf(
                $lang['ControlReuseExplainProposalMatch'] ?? 'Similar proposal #%d (score: %.0f%%).',
                $id,
                $score
            );
        } else {
            $lines[] = sprintf(
                $lang['ControlReuseExplainControlMatch'] ?? 'Reused control #%d (score: %.0f%%).',
                $id,
                $score
            );
        }
        if (!empty($decision['ce_warning']) || !empty($best['ce_warning'])) {
            $lines[] = $lang['ControlReuseExplainCeWarning']
                ?? 'Effectiveness differs significantly — review CE before reusing.';
        }
        if (($decision['decision'] ?? '') === 'reuse') {
            $lines[] = $lang['ControlReuseExplainAvoidedDup']
                ?? 'Avoided duplicate control creation.';
        }
    }

    return [
        'summary' => implode(' ', $lines),
        'lines' => $lines,
        'title_query' => $title,
    ];
}

/**
 * Full reuse check — main entry point.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function ce_reuse_check(array $input): array
{
    $candidates = ce_reuse_find_candidates($input);
    $top = array_slice($candidates, 0, 3);
    $decision = ce_reuse_decide($top);
    $explain = ce_reuse_explain($input, $decision, $top);

    return [
        'decision' => $decision['decision'],
        'matched_control_id' => $decision['matched_control_id'],
        'matched_proposal_id' => $decision['matched_proposal_id'],
        'matched_target_type' => $decision['matched_target_type'],
        'score' => $decision['score'],
        'confidence' => $decision['confidence'],
        'ce_warning' => !empty($decision['ce_warning']),
        'candidates' => array_map(static function (array $c): array {
            return [
                'id' => (int) ($c['id'] ?? 0),
                'target_type' => (string) ($c['target_type'] ?? $c['kind'] ?? ''),
                'kind' => (string) ($c['target_type'] ?? $c['kind'] ?? ''),
                'title' => (string) ($c['title'] ?? ''),
                'score' => (float) ($c['score'] ?? 0),
                'status' => (string) ($c['status'] ?? ''),
                'ce_warning' => !empty($c['ce_warning']),
            ];
        }, $top),
        'explain' => $explain,
        'suggest_reuse' => in_array($decision['decision'], ['reuse', 'suggest'], true),
    ];
}

/**
 * Rank available library controls for target planning (P6.1b).
 *
 * @param int[] $available_control_ids
 * @return int[]
 */
function ce_reuse_rank_controls_for_risk(int $risk_display_id, array $available_control_ids, int $limit = 20): array
{
    if ($available_control_ids === [] || $risk_display_id <= 0 || !ce_reuse_tables_ready()) {
        return $available_control_ids;
    }

    $context_title = ce_reuse_risk_context_title($risk_display_id);
    if ($context_title === '') {
        return $available_control_ids;
    }

    $input = ['title' => $context_title, 'ce_l' => 0, 'ce_i' => 0, 'limit' => count($available_control_ids)];
    $db = db_open();
    $scored = [];
    foreach ($available_control_ids as $cid) {
        $cid = (int) $cid;
        if ($cid <= 0) {
            continue;
        }
        $rank_cols = 'id, short_name, long_name';
        if (field_exists_in_table('tags', 'framework_controls')) {
            $rank_cols .= ', tags';
        }
        if (field_exists_in_table('normalized_title', 'framework_controls')) {
            $rank_cols .= ', normalized_title';
        }
        $stmt = $db->prepare(
            "SELECT {$rank_cols}
             FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1"
        );
        $stmt->bindValue(':id', $cid, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            continue;
        }
        $candidate = ce_reuse_build_candidate_row('control', $cid, $row, $db);
        $breakdown = ce_reuse_score($input, $candidate);
        $scored[] = ['id' => $cid, 'score' => (float) $breakdown['score']];
    }
    db_close($db);

    usort($scored, static fn ($a, $b) => ($b['score'] ?? 0) <=> ($a['score'] ?? 0));

    $ranked = array_map(static fn ($r) => (int) $r['id'], array_slice($scored, 0, $limit));
    $tail = array_values(array_diff($available_control_ids, $ranked));

    return array_merge($ranked, $tail);
}

function ce_reuse_risk_context_title(int $risk_display_id): string
{
    if (!function_exists('get_risk_by_id')) {
        require_once __DIR__ . '/functions.php';
    }
    $risk = get_risk_by_id($risk_display_id);
    if (!is_array($risk)) {
        return '';
    }

    $parts = [];
    foreach (['subject', 'assessment', 'notes'] as $field) {
        $val = trim((string) ($risk[$field] ?? ''));
        if ($val !== '' && function_exists('try_decrypt')) {
            $val = trim((string) try_decrypt($val));
        }
        if ($val !== '') {
            $parts[] = $val;
        }
    }

    return implode(' ', $parts);
}

/**
 * @param array<string, mixed> $meta
 */
function ce_reuse_write_audit(
    string $action,
    int $user_id,
    int $risk_display_id = 0,
    array $meta = []
): void {
    if (!function_exists('write_log')) {
        return;
    }

    $detail = $action;
    if ($meta !== []) {
        $detail .= ' ' . json_encode($meta, JSON_UNESCAPED_UNICODE);
    }

    if ($risk_display_id > 0) {
        write_log($risk_display_id, $user_id, $detail, 'risk');
    }
    write_log(max(1, $user_id), $user_id, $detail, 'control');
}

function ce_reuse_persist_proposal_metadata(int $proposal_id, string $title, $tags = null): void
{
    if ($proposal_id <= 0 || !ce_proposal_tables_ready()) {
        return;
    }
    if (!field_exists_in_table('normalized_title', 'control_proposals')) {
        return;
    }

    $norm = ce_reuse_normalize($title, $tags);
    $tags_json = json_encode($norm['tags'], JSON_UNESCAPED_UNICODE);

    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE control_proposals SET normalized_title = :nt, tags = :tags WHERE id = :id'
    );
    $stmt->bindValue(':nt', $norm['normalized_title']);
    $stmt->bindValue(':tags', $tags_json);
    $stmt->bindValue(':id', $proposal_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

function ce_reuse_persist_control_metadata(int $control_id, string $title, $tags = null): void
{
    if ($control_id <= 0 || !table_exists('framework_controls')) {
        return;
    }
    if (!field_exists_in_table('normalized_title', 'framework_controls')) {
        return;
    }

    $norm = ce_reuse_normalize($title, $tags);
    $tags_json = json_encode($norm['tags'], JSON_UNESCAPED_UNICODE);

    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE framework_controls SET normalized_title = :nt, tags = :tags WHERE id = :id'
    );
    $stmt->bindValue(':nt', $norm['normalized_title']);
    $stmt->bindValue(':tags', $tags_json);
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

/**
 * Enrich explain / contribution payload with reuse metadata.
 *
 * @param array<string, mixed> $payload
 * @return array<string, mixed>
 */
function ce_reuse_enrich_explain(array $payload): array
{
    if (empty($payload['control_contributions']) || !is_array($payload['control_contributions'])) {
        return $payload;
    }

    $reuse_notes = [];
    foreach ($payload['control_contributions'] as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0 || (function_exists('ce_proposal_is_synthetic_control_id')
            && ce_proposal_is_synthetic_control_id($cid))
        ) {
            continue;
        }
        if (!empty($row['reuse_score']) && (float) $row['reuse_score'] >= CE_REUSE_THRESHOLD_SUGGEST) {
            $reuse_notes[] = sprintf(
                'Control #%d reused (score: %.0f%%)',
                $cid,
                (float) $row['reuse_score']
            );
        }
    }

    if ($reuse_notes !== []) {
        $payload['reuse_decisions'] = $reuse_notes;
        if (!isset($payload['explain']) || !is_array($payload['explain'])) {
            $payload['explain'] = [];
        }
        $payload['explain']['reuse'] = $reuse_notes;
    }

    return $payload;
}

/**
 * @param array<string, mixed> $input
 * @param array{normalized_title: string, tokens: string[], tags: string[]} $norm
 */
function ce_reuse_input_hash(array $input, array $norm): string
{
    $payload = json_encode([
        'title' => $norm['normalized_title'],
        'tags' => $norm['tags'],
        'ce_l' => $input['ce_l'] ?? $input['ce_likelihood'] ?? 0,
        'ce_i' => $input['ce_i'] ?? $input['ce_impact'] ?? 0,
    ], JSON_UNESCAPED_UNICODE);

    return hash('sha256', (string) $payload);
}

function ce_reuse_cache_get(string $source_hash, int $target_id, string $target_type): ?float
{
    if (!ce_reuse_cache_ready() || $target_id <= 0) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT score FROM control_similarity_cache
         WHERE source_hash = :sh AND target_id = :tid AND target_type = :tt
           AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->bindValue(':sh', $source_hash);
    $stmt->bindValue(':tid', $target_id, PDO::PARAM_INT);
    $stmt->bindValue(':tt', $target_type);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if ($row === false) {
        return null;
    }

    return (float) ($row['score'] ?? 0);
}

function ce_reuse_cache_put(string $source_hash, int $target_id, string $target_type, float $score): void
{
    if (!ce_reuse_cache_ready() || $target_id <= 0) {
        return;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO control_similarity_cache (source_hash, target_id, target_type, score, created_at)
         VALUES (:sh, :tid, :tt, :score, NOW())'
    );
    $stmt->bindValue(':sh', $source_hash);
    $stmt->bindValue(':tid', $target_id, PDO::PARAM_INT);
    $stmt->bindValue(':tt', $target_type);
    $stmt->bindValue(':score', $score);
    $stmt->execute();
    db_close($db);
}

/**
 * Backfill normalized_title for existing rows (upgrade helper).
 */
function ce_reuse_backfill_normalized_titles(PDO $db): void
{
    if (table_exists('framework_controls') && field_exists_in_table('normalized_title', 'framework_controls')) {
        $stmt = $db->query(
            "SELECT id, short_name, long_name FROM framework_controls WHERE deleted = 0"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $title = trim((string) (($row['short_name'] ?? '') ?: ($row['long_name'] ?? '')));
            if ($title === '') {
                continue;
            }
            $norm = ce_reuse_normalize($title);
            $upd = $db->prepare(
                'UPDATE framework_controls SET normalized_title = :nt WHERE id = :id'
            );
            $upd->bindValue(':nt', $norm['normalized_title']);
            $upd->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
            $upd->execute();
        }
    }

    if (table_exists('control_proposals') && field_exists_in_table('normalized_title', 'control_proposals')) {
        $stmt = $db->query('SELECT id, title FROM control_proposals');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $title = trim((string) ($row['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $norm = ce_reuse_normalize($title);
            $upd = $db->prepare(
                'UPDATE control_proposals SET normalized_title = :nt WHERE id = :id'
            );
            $upd->bindValue(':nt', $norm['normalized_title']);
            $upd->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
            $upd->execute();
        }
    }
}
