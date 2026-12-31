<?php

declare(strict_types=1);

/**
 * AI Classification — deterministic rule engine + question engine tests.
 *
 * 23 assertions covering:
 *   - condition/group semantics (ALL / ANY / NONE / RULE EQ / RULE NEQ)
 *   - deterministic HIGH/MEDIUM/LOW classification (banking, credit, exclusions)
 *   - question engine metadata + evidence policy
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ai_classification_engine_test.php
 */

require_once dirname(__DIR__) . '/ai_classification/includes/ai_classification_engine.php';
require_once dirname(__DIR__) . '/ai_classification/includes/ai_classification_questions.php';

function ai_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

/**
 * Static rule set mirroring migration 119 (VN_AI_PL_CLASSIFIER v1.0.0).
 */
function ai_test_rule_set(): array
{
    $bankingGroup = [
        'group_logic' => 'ALL',
        'conditions' => [
            ['condition_type' => 'ANSWER', 'answer_code' => 'HIGH-BANK-01', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
            ['condition_type' => 'ANSWER', 'answer_code' => 'HIGH-BANK-02', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
            ['condition_type' => 'ANSWER', 'answer_code' => 'HIGH-BANK-03', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
        ],
    ];
    $creditGroup = [
        'group_logic' => 'ALL',
        'conditions' => [
            ['condition_type' => 'ANSWER', 'answer_code' => 'HIGH-CREDIT-01', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
            ['condition_type' => 'ANSWER', 'answer_code' => 'HIGH-CREDIT-02', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
            ['condition_type' => 'ANSWER', 'answer_code' => 'HIGH-CREDIT-03', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
        ],
    ];
    $highCompositeGroup = [
        'group_logic' => 'ANY',
        'conditions' => [
            ['condition_type' => 'RULE', 'answer_code' => null, 'operator' => 'EQ', 'expected_value' => null, 'sub_rule_code' => 'HIGH_BANKING_TRANSACTION'],
            ['condition_type' => 'RULE', 'answer_code' => null, 'operator' => 'EQ', 'expected_value' => null, 'sub_rule_code' => 'HIGH_CREDIT_DECISION'],
        ],
    ];
    $mediumAllGroup = [
        'group_logic' => 'ALL',
        'conditions' => [
            ['condition_type' => 'RULE', 'answer_code' => null, 'operator' => 'NEQ', 'expected_value' => null, 'sub_rule_code' => 'HIGH'],
            ['condition_type' => 'ANSWER', 'answer_code' => 'MEDIUM-01', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
        ],
    ];
    $mediumNoneGroup = [
        'group_logic' => 'NONE',
        'conditions' => [
            ['condition_type' => 'ANSWER', 'answer_code' => 'MEDIUM-EX-01', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
            ['condition_type' => 'ANSWER', 'answer_code' => 'MEDIUM-EX-02', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
            ['condition_type' => 'ANSWER', 'answer_code' => 'MEDIUM-EX-03', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
            ['condition_type' => 'ANSWER', 'answer_code' => 'MEDIUM-EX-04', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
            ['condition_type' => 'ANSWER', 'answer_code' => 'MEDIUM-EX-05', 'operator' => 'EQ', 'expected_value' => 'YES', 'sub_rule_code' => null],
        ],
    ];

    return [
        'rule_set_version_id' => 1,
        'version_label' => '1.0.0',
        'rules' => [
            'HIGH' => [
                'rule_id' => 1,
                'rule_code' => 'HIGH',
                'rule_name' => 'High Risk Composite',
                'risk_level' => 'HIGH',
                'rule_type' => 'HIGH',
                'rule_kind' => 'COMPOSITE',
                'priority' => 5,
                'groups' => [$highCompositeGroup],
            ],
            'HIGH_BANKING_TRANSACTION' => [
                'rule_id' => 2,
                'rule_code' => 'HIGH_BANKING_TRANSACTION',
                'rule_name' => 'Automated High-Value Banking Transaction',
                'risk_level' => 'HIGH',
                'rule_type' => 'HIGH',
                'rule_kind' => 'TRIGGER',
                'priority' => 10,
                'groups' => [$bankingGroup],
            ],
            'HIGH_CREDIT_DECISION' => [
                'rule_id' => 3,
                'rule_code' => 'HIGH_CREDIT_DECISION',
                'rule_name' => 'Automated Credit Decision',
                'risk_level' => 'HIGH',
                'rule_type' => 'HIGH',
                'rule_kind' => 'TRIGGER',
                'priority' => 20,
                'groups' => [$creditGroup],
            ],
            'MEDIUM' => [
                'rule_id' => 4,
                'rule_code' => 'MEDIUM',
                'rule_name' => 'Misleading / Manipulative AI Interaction',
                'risk_level' => 'MEDIUM',
                'rule_type' => 'MEDIUM_TRIGGER',
                'rule_kind' => 'TRIGGER',
                'priority' => 100,
                'groups' => [$mediumAllGroup, $mediumNoneGroup],
            ],
        ],
    ];
}

$rs = ai_test_rule_set();

/* ---------------- 1. Answer normalization ---------------- */
$norm = ai_classify_normalize_answers(['a' => 'YES', 'b' => 'no', 'c' => 'CÓ', 'd' => 'TRUE', 'e' => '0']);
ai_assert($norm['a'] === 'YES', 'normalize YES variant');
ai_assert($norm['b'] === 'NO', 'normalize NO variant');
ai_assert($norm['c'] === 'YES', 'normalize Vietnamese CO variant');
ai_assert($norm['d'] === 'YES', 'normalize TRUE variant');
ai_assert($norm['e'] === 'NO', 'normalize 0 variant');

/* ---------------- 2-5. Group semantics (unit conditions) ---------------- */
$allTrue = ['group_logic' => 'ALL', 'conditions' => [
    ['condition_type' => 'ANSWER', 'answer_code' => 'Q1', 'operator' => 'EQ', 'expected_value' => 'YES'],
    ['condition_type' => 'ANSWER', 'answer_code' => 'Q2', 'operator' => 'EQ', 'expected_value' => 'NO'],
]];
$sub = static fn(string $code): bool => false;
ai_assert(ai_classify_group_matches($allTrue, ['Q1' => 'YES', 'Q2' => 'NO'], $sub), 'ALL group all satisfied');
ai_assert(!ai_classify_group_matches($allTrue, ['Q1' => 'YES', 'Q2' => 'YES'], $sub), 'ALL group one violated');

$anyGroup = ['group_logic' => 'ANY', 'conditions' => [
    ['condition_type' => 'ANSWER', 'answer_code' => 'Q1', 'operator' => 'EQ', 'expected_value' => 'YES'],
    ['condition_type' => 'ANSWER', 'answer_code' => 'Q2', 'operator' => 'EQ', 'expected_value' => 'YES'],
]];
ai_assert(ai_classify_group_matches($anyGroup, ['Q1' => 'NO', 'Q2' => 'YES'], $sub), 'ANY group at least one satisfied');
ai_assert(!ai_classify_group_matches($anyGroup, ['Q1' => 'NO', 'Q2' => 'NO'], $sub), 'ANY group none satisfied');

$noneGroup = ['group_logic' => 'NONE', 'conditions' => [
    ['condition_type' => 'ANSWER', 'answer_code' => 'Q1', 'operator' => 'EQ', 'expected_value' => 'YES'],
    ['condition_type' => 'ANSWER', 'answer_code' => 'Q2', 'operator' => 'EQ', 'expected_value' => 'YES'],
]];
ai_assert(ai_classify_group_matches($noneGroup, ['Q1' => 'NO', 'Q2' => 'NO'], $sub), 'NONE group all false satisfied');
ai_assert(!ai_classify_group_matches($noneGroup, ['Q1' => 'YES', 'Q2' => 'NO'], $sub), 'NONE group one true violated');

/* ---------------- 6-7. RULE sub-conditions ---------------- */
$ruleEq = ['condition_type' => 'RULE', 'operator' => 'EQ', 'sub_rule_code' => 'SUB_X'];
ai_assert(ai_classify_condition_matches($ruleEq, [], static fn(string $c): bool => $c === 'SUB_X'), 'RULE EQ matches when sub-rule matches');
ai_assert(!ai_classify_condition_matches($ruleEq, [], static fn(string $c): bool => $c === 'OTHER'), 'RULE EQ fails when sub-rule does not match');

$ruleNeq = ['condition_type' => 'RULE', 'operator' => 'NEQ', 'sub_rule_code' => 'SUB_X'];
ai_assert(ai_classify_condition_matches($ruleNeq, [], static fn(string $c): bool => $c === 'SUB_X') === false, 'RULE NEQ fails when sub-rule matches');
ai_assert(ai_classify_condition_matches($ruleNeq, [], static fn(string $c): bool => $c === 'OTHER'), 'RULE NEQ matches when sub-rule does not match');

/* ---------------- 8. Cyclic rule guard (no infinite loop) ---------------- */
$GLOBALS['__ai_classify_rules'] = [
    'A' => ['rule_code' => 'A', 'groups' => [[
        'group_logic' => 'ANY',
        'conditions' => [['condition_type' => 'RULE', 'operator' => 'EQ', 'sub_rule_code' => 'B']],
    ]]],
    'B' => ['rule_code' => 'B', 'groups' => [[
        'group_logic' => 'ANY',
        'conditions' => [['condition_type' => 'RULE', 'operator' => 'EQ', 'sub_rule_code' => 'A']],
    ]]],
];
$memo = [];
ai_assert(ai_classify_rule_matches($GLOBALS['__ai_classify_rules']['A'], [], $memo) === false, 'cyclic rules terminate as non-match');
unset($GLOBALS['__ai_classify_rules']);

/* ---------------- 9-12. Deterministic HIGH classification ---------------- */
$bankingHigh = [
    'HIGH-BANK-01' => 'YES', 'HIGH-BANK-02' => 'YES', 'HIGH-BANK-03' => 'YES',
    'HIGH-CREDIT-01' => 'NO', 'HIGH-CREDIT-02' => 'NO', 'HIGH-CREDIT-03' => 'NO',
    'MEDIUM-01' => 'NO',
];
$r = ai_classify_deterministic($rs, $bankingHigh);
ai_assert($r['risk_level'] === 'HIGH', 'banking trigger classifies HIGH');
ai_assert($r['matched_rule'] === 'HIGH', 'HIGH composite rule is the matched rule');
ai_assert($r['rule_version_label'] === '1.0.0', 'rule version label captured');

$creditHigh = [
    'HIGH-BANK-01' => 'NO', 'HIGH-BANK-02' => 'NO', 'HIGH-BANK-03' => 'NO',
    'HIGH-CREDIT-01' => 'YES', 'HIGH-CREDIT-02' => 'YES', 'HIGH-CREDIT-03' => 'YES',
    'MEDIUM-01' => 'NO',
];
ai_assert(ai_classify_deterministic($rs, $creditHigh)['risk_level'] === 'HIGH', 'credit trigger classifies HIGH');

$bothHigh = array_merge($bankingHigh, [
    'HIGH-CREDIT-01' => 'YES', 'HIGH-CREDIT-02' => 'YES', 'HIGH-CREDIT-03' => 'YES',
]);
ai_assert(ai_classify_deterministic($rs, $bothHigh)['risk_level'] === 'HIGH', 'both triggers classify HIGH');

$partialBanking = [
    'HIGH-BANK-01' => 'YES', 'HIGH-BANK-02' => 'YES', 'HIGH-BANK-03' => 'NO',
    'HIGH-CREDIT-01' => 'NO', 'HIGH-CREDIT-02' => 'NO', 'HIGH-CREDIT-03' => 'NO',
    'MEDIUM-01' => 'NO',
];
$rPartial = ai_classify_deterministic($rs, $partialBanking);
ai_assert($rPartial['risk_level'] !== 'HIGH', 'partial banking trigger does NOT classify HIGH');
ai_assert($rPartial['risk_level'] === 'LOW', 'partial banking trigger falls through to LOW');

/* ---------------- 13-16. MEDIUM classification + exclusions ---------------- */
$mediumCase = [
    'HIGH-BANK-01' => 'NO', 'HIGH-BANK-02' => 'NO', 'HIGH-BANK-03' => 'NO',
    'HIGH-CREDIT-01' => 'NO', 'HIGH-CREDIT-02' => 'NO', 'HIGH-CREDIT-03' => 'NO',
    'MEDIUM-01' => 'YES',
    'MEDIUM-EX-01' => 'NO', 'MEDIUM-EX-02' => 'NO', 'MEDIUM-EX-03' => 'NO',
    'MEDIUM-EX-04' => 'NO', 'MEDIUM-EX-05' => 'NO',
];
$rMed = ai_classify_deterministic($rs, $mediumCase);
ai_assert($rMed['risk_level'] === 'MEDIUM', 'misleading AI with no exclusions classifies MEDIUM');
ai_assert($rMed['matched_rule'] === 'MEDIUM', 'MEDIUM rule is the matched rule');

$excludedCase = $mediumCase;
$excludedCase['MEDIUM-EX-01'] = 'YES';
ai_assert(ai_classify_deterministic($rs, $excludedCase)['risk_level'] === 'LOW', 'MEDIUM-EX-01 exclusion downgrades to LOW');

$excludedCase2 = $mediumCase;
$excludedCase2['MEDIUM-EX-05'] = 'YES';
ai_assert(ai_classify_deterministic($rs, $excludedCase2)['risk_level'] === 'LOW', 'MEDIUM-EX-05 exclusion downgrades to LOW');

$mediumHighConflict = array_merge($mediumCase, [
    'HIGH-BANK-01' => 'YES', 'HIGH-BANK-02' => 'YES', 'HIGH-BANK-03' => 'YES',
]);
ai_assert(ai_classify_deterministic($rs, $mediumHighConflict)['risk_level'] === 'HIGH', 'HIGH trigger overrides MEDIUM');

/* ---------------- 17-18. LOW fallback + determinism ---------------- */
$allNo = [
    'HIGH-BANK-01' => 'NO', 'HIGH-BANK-02' => 'NO', 'HIGH-BANK-03' => 'NO',
    'HIGH-CREDIT-01' => 'NO', 'HIGH-CREDIT-02' => 'NO', 'HIGH-CREDIT-03' => 'NO',
    'MEDIUM-01' => 'NO',
    'MEDIUM-EX-01' => 'NO', 'MEDIUM-EX-02' => 'NO', 'MEDIUM-EX-03' => 'NO',
    'MEDIUM-EX-04' => 'NO', 'MEDIUM-EX-05' => 'NO',
];
$rLow = ai_classify_deterministic($rs, $allNo);
ai_assert($rLow['risk_level'] === 'LOW', 'all NO falls through to LOW');

$runA = ai_classify_deterministic($rs, $bankingHigh);
$runB = ai_classify_deterministic($rs, $bankingHigh);
ai_assert($runA['risk_level'] === $runB['risk_level'] && $runA['matched_rule'] === $runB['matched_rule'], 'deterministic: same answers -> same result');

/* ---------------- 19-20. Question engine: metadata count ---------------- */
$questions = ai_question_load_by_code(ai_test_pdo());
ai_assert(count($questions) === 12, 'exactly 12 questions in active rule set');
$codes = array_keys($questions);
foreach (['HIGH-BANK-01', 'HIGH-BANK-02', 'HIGH-BANK-03', 'HIGH-CREDIT-01', 'HIGH-CREDIT-02', 'HIGH-CREDIT-03', 'MEDIUM-01', 'MEDIUM-EX-01', 'MEDIUM-EX-02', 'MEDIUM-EX-03', 'MEDIUM-EX-04', 'MEDIUM-EX-05'] as $c) {
    ai_assert(in_array($c, $codes, true), "question {$c} present");
}

/* ---------------- 21. Question engine: purposes -> steps ---------------- */
$stepsBanking = ai_question_steps_for_purpose(['banking']);
ai_assert(in_array(2, $stepsBanking, true) && !in_array(3, $stepsBanking, true), 'banking purpose selects step 2 only');
$stepsCredit = ai_question_steps_for_purpose(['credit']);
ai_assert(in_array(3, $stepsCredit, true) && !in_array(2, $stepsCredit, true), 'credit purpose selects step 3 only');
$stepsNone = ai_question_steps_for_purpose([]);
ai_assert(in_array(2, $stepsNone, true) && in_array(3, $stepsNone, true), 'no purpose defaults to all HIGH steps');

/* ---------------- 22-23. Question engine: evidence policy ---------------- */
ai_assert(ai_question_answers_require_evidence(ai_test_pdo(), 'HIGH-BANK-01', 'YES'), 'evidence required for YES answer');
ai_assert(!ai_question_answers_require_evidence(ai_test_pdo(), 'HIGH-BANK-01', 'NO'), 'evidence optional for NO answer');

echo "All AI Classification engine tests passed.\n";

/**
 * PDO to the application DB (must exist for the metadata assertions).
 */
function ai_test_pdo(): PDO
{
    static $db = null;
    if ($db === null) {
        require_once dirname(__DIR__) . '/includes/functions.php';
        $db = db_open();
    }

    return $db;
}