<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * AI Classification Question Engine — metadata-driven questionnaire.
 *
 * Questions are metadata rows in ai_classification_questions. The wizard is
 * data-driven: no question is hard-coded. Helpers:
 *   ai_question_load_grouped()  — all active questions grouped by step
 *   ai_question_filter_for_category() — questions for a system's purposes
 *   ai_question_evidence_required() — user-scalable evidence mandates
 */

/**
 * @return array<int, array<int, array<string, mixed>>> step => ordered questions
 */
function ai_question_load_grouped(PDO $db): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $stmt = $db->query(
        'SELECT q.*, rsv.version_label
         FROM ai_classification_questions q
         INNER JOIN ai_classification_rule_set_versions rsv ON rsv.id = q.rule_set_version_id
         INNER JOIN ai_classification_rule_sets rs ON rs.id = rsv.rule_set_id
         WHERE q.status = \'active\'
           AND rsv.status = \'active\'
           AND rs.status = \'active\'
         ORDER BY q.wizard_step ASC, q.sort_order ASC, q.id ASC'
    );
    $grouped = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $step = (int) $row['wizard_step'];
        $grouped[$step][] = $row;
    }

    $cache = $grouped;
    return $cache;
}

/**
 * @return array<int, array<string, mixed>> ordered flat list keyed by question_code
 */
function ai_question_load_by_code(PDO $db): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $out = [];
    foreach (ai_question_load_grouped($db) as $step => $qs) {
        foreach ($qs as $q) {
            $out[(string) $q['question_code']] = $q;
        }
    }

    $cache = $out;
    return $out;
}

/**
 * Steps eligible given the system's purpose flags (banking/credit).
 * HIGH-01 (banking) and HIGH-02 (credit) are shown only when relevant purposes
 * were declared at system definition; the wizard still defaults to all steps
 * when no purpose metadata is available (safest behavior).
 *
 * @return list<int>
 */
function ai_question_steps_for_purpose(array $purposes): array
{
    $steps = [1, 4, 5]; // intake, MEDIUM-01, exclusions always required.

    $banking = in_array('banking', $purposes, true);
    $credit = in_array('credit', $purposes, true);

    if ($banking || $credit) {
        if ($banking) {
            $steps[] = 2;
        }
        if ($credit) {
            $steps[] = 3;
        }
    } else {
        // No purpose declared: include both HIGH steps so nothing is skipped.
        $steps[] = 2;
        $steps[] = 3;
    }

    return array_values(array_unique($steps));
}

/**
 * Evidence is mandatory for every question in this spec baseline.
 * Returns the per-question mandates merged with question metadata.
 *
 * @return array<string, array<string, mixed>> question_code => [question, evidence_required]
 */
function ai_question_evidence_policy(PDO $db): array
{
    $out = [];
    foreach (ai_question_load_by_code($db) as $code => $q) {
        $out[$code] = [
            'question_code' => $code,
            'question_text' => (string) ($q['question_text'] ?? ''),
            'evidence_required' => (int) ($q['evidence_required'] ?? 1) === 1,
            'category' => (string) ($q['category'] ?? ''),
        ];
    }

    return $out;
}

/**
 * True when the user must supply at least one evidence row for a YES answer.
 */
function ai_question_answers_require_evidence(PDO $db, string $questionCode, string $answer): bool
{
    $policy = ai_question_evidence_policy($db);
    if (!isset($policy[$questionCode])) {
        return false;
    }

    $answerNorm = strtoupper(trim($answer));
    $requiredByQuestion = $policy[$questionCode]['evidence_required'];

    // Spec: mandatory for YES, optional for NO.
    return $requiredByQuestion && $answerNorm === 'YES';
}