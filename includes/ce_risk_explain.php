<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_target_policy.php';

/**
 * P5 — Structured narrative + decision support from get_risk_scores() payload.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_risk_build_explain_narrative(array $scores): array
{
    if (!function_exists('ce_risk_ce_axes_improved')) {
        require_once __DIR__ . '/ce_risk_validation.php';
    }

    $explain = (array) ($scores['explain'] ?? []);
    if ($explain === [] && function_exists('ce_build_risk_calculation_explain')) {
        $explain = ce_build_risk_calculation_explain($scores);
    }

    $inh = (array) ($explain['inherent'] ?? $scores['inherent'] ?? []);
    $cur = (array) ($explain['current'] ?? $scores['current'] ?? []);
    $tgt = (array) ($explain['target'] ?? $scores['target'] ?? []);
    $audit = (array) ($scores['audit'] ?? []);
    $validation = (array) ($scores['validation'] ?? []);

    $inh_score = (int) round((float) ($inh['score'] ?? 0));
    $cur_score = (int) round((float) ($cur['score'] ?? 0));
    $tgt_score = (int) round((float) ($tgt['score'] ?? 0));
    $ce_cur_l = (float) ($audit['CE_current_L'] ?? $cur['CE_L'] ?? 0);
    $ce_cur_i = (float) ($audit['CE_current_I'] ?? $cur['CE_I'] ?? 0);
    $ce_tgt_l = (float) ($audit['CE_target_L'] ?? $tgt['CE_total_L'] ?? 0);
    $ce_tgt_i = (float) ($audit['CE_target_I'] ?? $tgt['CE_total_I'] ?? 0);

    $improved = ce_risk_ce_axes_improved($ce_cur_l, $ce_cur_i, $ce_tgt_l, $ce_tgt_i);
    $lines = [];

    $lines[] = sprintf(
        'Inherent Risk: %d (L=%d, I=%d)',
        $inh_score,
        (int) ($inh['L'] ?? 0),
        (int) ($inh['I'] ?? 0)
    );
    $lines[] = sprintf(
        'Current Risk: %d (CE %s / %s)',
        $cur_score,
        ce_format_ce_percent($ce_cur_l),
        ce_format_ce_percent($ce_cur_i)
    );
    $lines[] = sprintf(
        'Target Risk: %d (CE %s / %s)',
        $tgt_score,
        ce_format_ce_percent($ce_tgt_l),
        ce_format_ce_percent($ce_tgt_i)
    );

    if (!$improved && abs($tgt_score - $cur_score) < 1) {
        $lines[] = 'No valid improvement detected → target matches current (non-degradation baseline).';
    } elseif ($improved && $tgt_score < $cur_score) {
        $lines[] = 'Target risk decreased because planned controls improved aggregate CE.';
    } elseif ($improved && $tgt_score >= $cur_score) {
        $lines[] = 'CE improved but discrete risk score unchanged (matrix snap).';
    }

    $ignored = (array) ($explain['ignored_controls'] ?? []);
    if ($ignored !== []) {
        $lines[] = 'Ignored / adjusted:';
        foreach ($ignored as $row) {
            $lines[] = '  • ' . (string) $row;
        }
    }

    if (!empty($validation['enforced'])) {
        $lines[] = 'Integrity enforcement: ' . (string) ($validation['enforcement'] ?? 'applied');
    }

    $rec = (array) ($scores['recommendation'] ?? []);
    if ($rec !== []) {
        $lines[] = 'Recommendation: ' . (string) ($rec['advice'] ?? '');
        $lines[] = sprintf(
            'Suggested CE: L %s, I %s → est. risk %s',
            ce_format_ce_percent((float) ($rec['suggested_CE_L'] ?? 0)),
            ce_format_ce_percent((float) ($rec['suggested_CE_I'] ?? 0)),
            (string) ($rec['estimated_risk'] ?? '')
        );
    }

    $appetite = (array) ($scores['appetite'] ?? []);
    if ($appetite !== []) {
        $within = !empty($appetite['within_appetite']);
        $gap = (float) ($appetite['gap'] ?? 0);
        $lines[] = $within
            ? 'Within appetite.'
            : sprintf('Above appetite (gap %s).', (string) round($gap, 1));
    }

    if (!$improved && $tgt_score === $cur_score && $ignored === []) {
        $lines[] = 'Decision: No improvement detected. Maintain or increase control effectiveness.';
    }

    return [
        'narrative' => implode("\n", $lines),
        'lines' => $lines,
        'improved' => $improved,
        'decision_summary' => $lines[count($lines) - 1] ?? '',
    ];
}

/**
 * Alias for API / legacy includes.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function risk_build_explain_narrative(array $scores): array
{
    return ce_risk_build_explain_narrative($scores);
}
