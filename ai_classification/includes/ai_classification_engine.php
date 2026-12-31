<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * AI Classification Rule Engine — deterministic rule-based classification.
 *
 * NO scoring. An assessment is classified by evaluating rule set conditions
 * against the collected answers:
 *   - HIGH   = ANY(HIGH_BANKING_TRANSACTION, HIGH_CREDIT_DECISION)
 *   - MEDIUM = NOT HIGH AND MEDIUM-01 = YES AND NONE(MEDIUM-EX-01..05 = YES)
 *   - LOW    = fallback
 *
 * Rule structure (loaded from DB):
 *   rules[rule_code] = [
 *     'rule_id' => int,
 *     'risk_level' => HIGH|MEDIUM|LOW,
 *     'rule_type' => string,
 *     'rule_kind' => TRIGGER|COMPOSITE,
 *     'priority' => int,
 *     'groups' => [
 *        ['group_logic' => ALL|ANY|NONE, 'conditions' => [
 *           ['condition_type'=>ANSWER|RULE, 'answer_code'=>?string,
 *            'operator'=>EQ|NEQ, 'expected_value'=>?string,
 *            'sub_rule_code'=>?string],
 *        ]],
 *     ],
 *   ]
 *
 * A rule matches when EVERY group matches.
 * A group matches:
 *   ALL  -> every condition TRUE
 *   ANY  -> at least one condition TRUE (empty -> FALSE)
 *   NONE -> every condition FALSE (empty -> TRUE)
 *
 * ANSWER condition: answer[answer_code] operator expected_value
 * RULE condition:   matches(sub_rule_code) operator TRUE
 */

/**
 * Normalize an answer map (question_code -> raw answer) to YES/NO/'NA' values.
 *
 * @param array<string, mixed> $answers
 * @return array<string, string>
 */
function ai_classify_normalize_answers(array $answers): array
{
    $out = [];
    foreach ($answers as $code => $value) {
        $code = (string) $code;
        if ($code === '') {
            continue;
        }
        $v = strtoupper(trim((string) $value));
        if (in_array($v, ['YES', 'Y', 'TRUE', '1', 'CÓ', 'CO'], true)) {
            $out[$code] = 'YES';
        } elseif (in_array($v, ['NO', 'N', 'FALSE', '0', 'KHÔNG', 'KHONG'], true)) {
            $out[$code] = 'NO';
        } else {
            $out[$code] = $v === '' ? '' : $v;
        }
    }

    return $out;
}

/**
 * @param array<string, mixed> $condition
 * @param array<string, string> $answers
 */
function ai_classify_condition_matches(array $condition, array $answers, callable $subRuleMatcher): bool
{
    $type = strtoupper((string) ($condition['condition_type'] ?? 'ANSWER'));
    $operator = strtoupper((string) ($condition['operator'] ?? 'EQ'));

    if ($type === 'RULE') {
        $subCode = (string) ($condition['sub_rule_code'] ?? '');
        $subMatches = $subCode !== '' && $subRuleMatcher($subCode);
        return $operator === 'NEQ' ? !$subMatches : $subMatches;
    }

    // ANSWER condition
    $answerCode = (string) ($condition['answer_code'] ?? '');
    $expected = (string) ($condition['expected_value'] ?? '');
    $actual = isset($answers[$answerCode]) ? (string) $answers[$answerCode] : '';
    $expectedNorm = strtoupper(trim($expected));

    // Missing answers never satisfy an EQ condition.
    if ($actual === '') {
        return $operator === 'NEQ';
    }
    $actualNorm = strtoupper(trim($actual));

    if ($operator === 'EQ') {
        return $actualNorm === $expectedNorm;
    }
    if ($operator === 'NEQ') {
        return $actualNorm !== $expectedNorm;
    }

    return false;
}

/**
 * @param array<string, mixed> $group
 * @param array<string, string> $answers
 */
function ai_classify_group_matches(array $group, array $answers, callable $subRuleMatcher): bool
{
    $logic = strtoupper((string) ($group['group_logic'] ?? 'ALL'));
    $conditions = $group['conditions'] ?? [];

    if ($logic === 'ALL') {
        foreach ($conditions as $cond) {
            if (!ai_classify_condition_matches($cond, $answers, $subRuleMatcher)) {
                return false;
            }
        }
        return true;
    }

    if ($logic === 'ANY') {
        foreach ($conditions as $cond) {
            if (ai_classify_condition_matches($cond, $answers, $subRuleMatcher)) {
                return true;
            }
        }
        return false;
    }

    if ($logic === 'NONE') {
        foreach ($conditions as $cond) {
            if (ai_classify_condition_matches($cond, $answers, $subRuleMatcher)) {
                return false;
            }
        }
        return true;
    }

    return false;
}

/**
 * Evaluate a rule. ALL groups must match. Memoized for RULE sub-conditions.
 *
 * @param array<string, mixed> $rule
 * @param array<string, string> $answers
 * @param array<string, bool> $memo
 * @param array<string, bool> $inProgress
 */
function ai_classify_rule_matches(array $rule, array $answers, array &$memo = [], array &$inProgress = []): bool
{
    $ruleCode = (string) ($rule['rule_code'] ?? '');
    if ($ruleCode !== '' && array_key_exists($ruleCode, $memo)) {
        return $memo[$ruleCode];
    }

    $matcher = function (string $code) use ($answers, &$memo, &$inProgress): bool {
        if (array_key_exists($code, $memo)) {
            return $memo[$code];
        }
        if (isset($inProgress[$code])) {
            // Cyclic reference: treat as non-match.
            return false;
        }
        if (!isset($GLOBALS['__ai_classify_rules'][$code])) {
            return false;
        }
        $inProgress[$code] = true;
        $result = ai_classify_rule_matches($GLOBALS['__ai_classify_rules'][$code], $answers, $memo, $inProgress);
        unset($inProgress[$code]);
        $memo[$code] = $result;

        return $result;
    };

    $groups = $rule['groups'] ?? [];
    foreach ($groups as $group) {
        if (!ai_classify_group_matches($group, $answers, $matcher)) {
            if ($ruleCode !== '') {
                $memo[$ruleCode] = false;
            }
            return false;
        }
    }

    if ($ruleCode !== '') {
        $memo[$ruleCode] = true;
    }
    return true;
}

/**
 * Load the active rule set for an assessment (rules + groups + conditions).
 *
 * @return array{rule_set_version_id:int, version_label:string, rules:array<string, array<string, mixed>>}|null
 */
function ai_classify_load_active_rule_set(PDO $db): ?array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $stmt = $db->query(
        'SELECT rsv.id AS rule_set_version_id, rsv.version_label
         FROM ai_classification_rule_set_versions rsv
         INNER JOIN ai_classification_rule_sets rs ON rs.id = rsv.rule_set_id
         WHERE rsv.status = \'active\'
           AND rs.status = \'active\'
         ORDER BY rsv.id ASC
         LIMIT 1'
    );
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false || (int) ($row['rule_set_version_id'] ?? 0) <= 0) {
        $cache = null;
        return null;
    }
    $rsvId = (int) $row['rule_set_version_id'];

    $rules = [];
    $stmt = $db->prepare(
        'SELECT id, rule_code, rule_name, risk_level, rule_type, rule_kind, description, priority, status
         FROM ai_classification_rules
         WHERE rule_set_version_id = :rsv AND status = \'active\'
         ORDER BY priority ASC, id ASC'
    );
    $stmt->execute([':rsv' => $rsvId]);
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $rules[(string) $r['rule_code']] = [
            'rule_id' => (int) $r['id'],
            'rule_code' => (string) $r['rule_code'],
            'rule_name' => (string) $r['rule_name'],
            'risk_level' => (string) $r['risk_level'],
            'rule_type' => (string) $r['rule_type'],
            'rule_kind' => (string) ($r['rule_kind'] ?? ''),
            'description' => (string) ($r['description'] ?? ''),
            'priority' => (int) $r['priority'],
            'groups' => [],
        ];
    }

    if ($rules === []) {
        $cache = null;
        return null;
    }

    $idToCode = [];
    foreach ($rules as $code => $rule) {
        $idToCode[$rule['rule_id']] = $code;
    }

    // Load groups.
    $groupsByRule = [];
    $groupsById = [];
    $stmt = $db->prepare(
        'SELECT id, rule_id, parent_group_id, group_logic, sort_order
         FROM ai_classification_condition_groups
         WHERE rule_id IN (SELECT id FROM ai_classification_rules WHERE rule_set_version_id = :rsv)
         ORDER BY sort_order ASC, id ASC'
    );
    $stmt->execute([':rsv' => $rsvId]);
    while ($g = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $groupId = (int) $g['id'];
        $groupsById[$groupId] = [
            'group_id' => $groupId,
            'rule_id' => (int) $g['rule_id'],
            'parent_group_id' => $g['parent_group_id'] !== null ? (int) $g['parent_group_id'] : null,
            'group_logic' => (string) $g['group_logic'],
            'sort_order' => (int) $g['sort_order'],
            'conditions' => [],
        ];
        $groupsByRule[(int) $g['rule_id']][] = $groupId;
    }

    // Load conditions.
    $stmt = $db->prepare(
        'SELECT id, rule_id, condition_group_id, answer_code, operator, expected_value,
                condition_type, sub_rule_code, sort_order
         FROM ai_classification_rule_conditions
         WHERE rule_id IN (SELECT id FROM ai_classification_rules WHERE rule_set_version_id = :rsv)
         ORDER BY condition_group_id ASC, sort_order ASC, id ASC'
    );
    $stmt->execute([':rsv' => $rsvId]);
    while ($c = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $cgId = (int) ($c['condition_group_id'] ?? 0);
        if (!isset($groupsById[$cgId])) {
            continue;
        }
        $groupsById[$cgId]['conditions'][] = [
            'condition_id' => (int) $c['id'],
            'rule_id' => (int) $c['rule_id'],
            'condition_type' => (string) $c['condition_type'],
            'answer_code' => $c['answer_code'] ?? null,
            'operator' => (string) $c['operator'],
            'expected_value' => $c['expected_value'] ?? null,
            'sub_rule_code' => $c['sub_rule_code'] ?? null,
            'sort_order' => (int) $c['sort_order'],
        ];
    }

    foreach ($rules as $code => &$rule) {
        foreach (($groupsByRule[$rule['rule_id']] ?? []) as $groupId) {
            if (($groupsById[$groupId]['parent_group_id'] ?? null) === null) {
                $rule['groups'][] = $groupsById[$groupId];
            }
        }
    }
    unset($rule);

    $cache = [
        'rule_set_version_id' => $rsvId,
        'version_label' => (string) $row['version_label'],
        'rules' => $rules,
    ];

    return $cache;
}

/**
 * Deterministic classification for a set of answers.
 *
 * @param array<string, mixed> $ruleSet payload from ai_classify_load_active_rule_set()
 * @param array<string, mixed> $answers raw answers (question_code => value)
 * @return array{risk_level:string, matched_rule:?string, rule_version_label:?string, rule_results:array<string, bool>}
 */
function ai_classify_deterministic(array $ruleSet, array $answers): array
{
    $normalized = ai_classify_normalize_answers($answers);
    $rules = $ruleSet['rules'] ?? [];

    $GLOBALS['__ai_classify_rules'] = $rules;
    $memo = [];

    $results = [];
    $matchedCode = null;
    $matchedLevel = 'LOW';

    foreach ($rules as $code => $rule) {
        $matched = ai_classify_rule_matches($rule, $normalized, $memo);
        $results[$code] = $matched;
        if ($matched && $matchedCode === null) {
            $matchedCode = $code;
            $matchedLevel = (string) ($rule['risk_level'] ?? 'LOW');
        }
    }

    unset($GLOBALS['__ai_classify_rules']);

    return [
        'risk_level' => strtoupper($matchedLevel),
        'matched_rule' => $matchedCode,
        'rule_version_label' => (string) ($ruleSet['version_label'] ?? ''),
        'rule_results' => $results,
    ];
}

/**
 * Classify a system's answers using the active rule set (DB-backed convenience).
 *
 * @param array<string, mixed> $answers
 * @return array{risk_level:string, matched_rule:?string, rule_version_label:string, rule_results:array<string, bool>}|null
 */
function ai_classify_answers(PDO $db, array $answers): ?array
{
    $ruleSet = ai_classify_load_active_rule_set($db);
    if ($ruleSet === null) {
        return null;
    }

    return ai_classify_deterministic($ruleSet, $answers);
}