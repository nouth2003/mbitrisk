<?php

declare(strict_types=1);

/**
 * Shared UI helpers for CE uncertainty / Monte Carlo panels (read-only).
 */

require_once realpath(__DIR__ . '/../../../includes/ce_monte_carlo_engine.php');
require_once realpath(__DIR__ . '/../../../includes/ce_portfolio_uncertainty_engine.php');

const CE_UNCERTAINTY_PROB_GREEN = 0.80;
const CE_UNCERTAINTY_PROB_YELLOW = 0.50;
const CE_UNCERTAINTY_FALSE_SECURITY_THRESHOLD = 0.70;
const CE_UNCERTAINTY_TAIL_RATIO_WARNING = 3.0;
const CE_UNCERTAINTY_PORTFOLIO_DEFAULT_LIMIT = 300;
const CE_UNCERTAINTY_LOW_CONFIDENCE_THRESHOLD = 0.50;
const CE_UNCERTAINTY_RBAC_PERMISSION = 'reporting_admin_access';

/**
 * RBAC gate for portfolio-level uncertainty views (read-only reporting).
 */
function ce_uncertainty_rbac_can_view_portfolio(int $user_id = 0): bool
{
    if ($user_id <= 0) {
        $user_id = (int) ($_SESSION['uid'] ?? 0);
    }
    if ($user_id <= 0) {
        return false;
    }
    if (!function_exists('rbac_can')) {
        require_once realpath(__DIR__ . '/../../../includes/rbac_unified.php');
    }

    return rbac_can($user_id, CE_UNCERTAINTY_RBAC_PERMISSION);
}

/**
 * Enforce RBAC on reporting entry points (pages / JSON export).
 */
function ce_uncertainty_rbac_require_portfolio(bool $json = false): void
{
    if (!function_exists('rbac_authorize')) {
        require_once realpath(__DIR__ . '/../../../includes/rbac_unified.php');
    }
    $user_id = (int) ($_SESSION['uid'] ?? 0);
    rbac_authorize($user_id, CE_UNCERTAINTY_RBAC_PERMISSION, null, $json);
}

/**
 * Probability gauge color class (green / yellow / red).
 */
function get_probability_color(float $probability): string
{
    if ($probability >= CE_UNCERTAINTY_PROB_GREEN) {
        return 'green';
    }
    if ($probability >= CE_UNCERTAINTY_PROB_YELLOW) {
        return 'yellow';
    }

    return 'red';
}

/**
 * Bootstrap-friendly CSS modifier for probability color.
 */
function ce_uncertainty_prob_css_class(float $probability): string
{
    return 'ce-uncertainty-prob--' . get_probability_color($probability);
}

/**
 * Format probability as whole-percent string.
 */
function format_percent(float $value, int $decimals = 0): string
{
    return number_format($value * 100.0, $decimals) . '%';
}

/**
 * Human-readable risk level from probability of meeting target.
 */
function risk_level_label(float $probability, array $lang = []): string
{
    if ($probability >= CE_UNCERTAINTY_PROB_GREEN) {
        return $lang['CEProbHigh'] ?? 'Safe';
    }
    if ($probability >= CE_UNCERTAINTY_PROB_YELLOW) {
        return $lang['CEProbModerate'] ?? 'Moderate';
    }

    return $lang['CEProbLow'] ?? 'At risk';
}

/**
 * Safe ratio a/b; returns 0 when denominator is negligible.
 */
function calculate_ratio(float $numerator, float $denominator): float
{
    if ($denominator <= 1e-9) {
        return $numerator > 1e-9 ? INF : 0.0;
    }

    return $numerator / $denominator;
}

/**
 * Deterministic gap statuses considered "OK" for false-security checks.
 */
function ce_uncertainty_deterministic_ok(string $status): bool
{
    return in_array($status, ['on_track', 'under_control'], true);
}

/**
 * Request-scoped cache for single-risk Monte Carlo simulation.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>|false
 */
function ce_uncertainty_simulate_risk_cached(int $risk_display_id, array $options = [])
{
    static $cache = [];

    $key = $risk_display_id . '|' . md5(json_encode($options));
    if (!array_key_exists($key, $cache)) {
        $cache[$key] = simulate_risk_ce($risk_display_id, $options);
    }

    return $cache[$key];
}

/**
 * Request-scoped cache for portfolio Monte Carlo simulation.
 *
 * @param array<string, mixed> $filters
 * @return array<string, mixed>
 */
function ce_uncertainty_simulate_portfolio_cached(array $filters = []): array
{
    static $cache = [];

    $normalized = array_merge([
        'limit' => CE_UNCERTAINTY_PORTFOLIO_DEFAULT_LIMIT,
        'iterations' => CE_PORTFOLIO_UNCERTAINTY_DEFAULT_ITERATIONS,
        'top_n' => 10,
        'only_active' => true,
    ], $filters);

    $key = md5(json_encode($normalized));
    if (!isset($cache[$key])) {
        $engine = get_portfolio_ce_uncertainty($normalized);
        $cache[$key] = ce_portfolio_uncertainty_to_legacy_portfolio($engine);
    }

    return $cache[$key];
}

/**
 * Count controls with low confidence driving wider simulation variance.
 */
function ce_uncertainty_count_low_confidence_controls(int $internal_id, float $threshold = CE_UNCERTAINTY_LOW_CONFIDENCE_THRESHOLD): int
{
    if (!function_exists('ce_monte_carlo_prepare_controls')) {
        return 0;
    }

    $specs = ce_monte_carlo_prepare_controls($internal_id);
    $count = 0;
    foreach ($specs as $spec) {
        $conf = $spec['confidence'] ?? null;
        if ($conf !== null && (float) $conf < $threshold) {
            $count++;
        }
    }

    return $count;
}

/**
 * Build auto-generated insight bullets for a single risk simulation.
 *
 * @param array<string, mixed> $sim
 * @return array<int, string>
 */
function ce_uncertainty_build_risk_insights(array $sim, array $lang = []): array
{
    $insights = [];
    $prob = (float) ($sim['probability_meeting_target'] ?? 0);
    $det_status = (string) ($sim['deterministic_gap']['status'] ?? '');
    $tail = (string) ($sim['downside_risk']['tail_risk_level'] ?? 'medium');
    $internal = (int) ($sim['internal_id'] ?? 0);

    if ($prob < CE_UNCERTAINTY_PROB_YELLOW) {
        $insights[] = $lang['CEInsightFailTarget']
            ?? 'High likelihood of failing target due to uncertainty.';
    }

    if (ce_uncertainty_deterministic_ok($det_status) && $prob < CE_UNCERTAINTY_FALSE_SECURITY_THRESHOLD) {
        $insights[] = $lang['CEInsightFalseSecurity']
            ?? 'False sense of security — deterministic indicates safe, simulation disagrees.';
    }

    if ($tail === 'high') {
        $insights[] = $lang['CEInsightTailRisk']
            ?? 'Material downside risk exists under adverse scenarios.';
    }

    if ($internal > 0) {
        $low_conf = ce_uncertainty_count_low_confidence_controls($internal);
        if ($low_conf > 0) {
            $tpl = $lang['CEInsightLowConfidence'] ?? '%d control(s) have low confidence, widening uncertainty bands.';
            $insights[] = sprintf($tpl, $low_conf);
        }
    }

    return $insights;
}

/**
 * Ratio warning label for P95 vs target residual.
 */
function ce_uncertainty_ratio_warning_label(float $ratio, array $lang = []): ?string
{
    if (!is_finite($ratio) || $ratio <= CE_UNCERTAINTY_TAIL_RATIO_WARNING) {
        return null;
    }

    $mult = (int) round($ratio);

    return sprintf(
        $lang['CERatioWorseThanTarget'] ?? '⚠ %dx worse than target',
        max(2, $mult)
    );
}

/**
 * Enrich portfolio simulation rows with dashboard fields (pure transform, no re-simulation).
 *
 * @param array<string, mixed> $portfolio
 * @return array<string, mixed>
 */
function ce_uncertainty_enrich_portfolio(array $portfolio): array
{
    $rows = (array) ($portfolio['risk_rows'] ?? $portfolio['worst_risks'] ?? []);
    if ($rows === [] && isset($portfolio['all_risks'])) {
        $rows = (array) $portfolio['all_risks'];
    }

    $enriched = [];
    $buckets = ['safe' => 0, 'moderate' => 0, 'at_risk' => 0];
    $high_tail = 0;
    $false_security = 0;
    $det_ok_total = 0;

    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $prob = (float) ($row['probability_meeting_target'] ?? 0);
        $target = (float) ($row['target_residual'] ?? 0);
        $p95 = (float) ($row['residual_p95'] ?? $row['worst_case_p95'] ?? 0);
        $ratio = calculate_ratio($p95, $target);
        $det = (string) ($row['deterministic_status'] ?? '');
        $det_ok = ce_uncertainty_deterministic_ok($det);
        $is_false_security = $det_ok && $prob < CE_UNCERTAINTY_FALSE_SECURITY_THRESHOLD;

        if ($prob >= CE_UNCERTAINTY_PROB_GREEN) {
            $buckets['safe']++;
        } elseif ($prob >= CE_UNCERTAINTY_PROB_YELLOW) {
            $buckets['moderate']++;
        } else {
            $buckets['at_risk']++;
        }

        if (($row['tail_risk_level'] ?? '') === 'high' || $ratio > CE_UNCERTAINTY_TAIL_RATIO_WARNING) {
            $high_tail++;
        }
        if ($is_false_security) {
            $false_security++;
        }
        if ($det_ok) {
            $det_ok_total++;
        }

        $enriched[] = array_merge($row, [
            'ratio_to_target' => is_finite($ratio) ? round($ratio, 2) : null,
            'false_security' => $is_false_security,
            'deterministic_ok' => $det_ok,
        ]);
    }

    $n = count($enriched);
    usort($enriched, static fn (array $a, array $b) => ($a['probability_meeting_target'] ?? 1) <=> ($b['probability_meeting_target'] ?? 1));

    $tail_sorted = $enriched;
    usort($tail_sorted, static fn (array $a, array $b) => ($b['residual_p95'] ?? 0) <=> ($a['residual_p95'] ?? 0));

    $portfolio['risk_rows'] = $enriched;
    $portfolio['probability_buckets'] = [
        'safe' => $buckets['safe'],
        'moderate' => $buckets['moderate'],
        'at_risk' => $buckets['at_risk'],
        'pct_safe' => $n > 0 ? round(($buckets['safe'] / $n) * 100.0, 1) : 0.0,
        'pct_moderate' => $n > 0 ? round(($buckets['moderate'] / $n) * 100.0, 1) : 0.0,
        'pct_at_risk' => $n > 0 ? round(($buckets['at_risk'] / $n) * 100.0, 1) : 0.0,
    ];
    $portfolio['insights_meta'] = [
        'high_tail_count' => $high_tail,
        'false_security_count' => $false_security,
        'deterministic_ok_count' => $det_ok_total,
        'false_security_pct_of_det_ok' => $det_ok_total > 0
            ? round(($false_security / $det_ok_total) * 100.0, 1)
            : 0.0,
    ];
    $portfolio['tail_risks_sorted'] = $tail_sorted;

    return $portfolio;
}

/**
 * Portfolio-level insight sentences for CRO dashboard.
 *
 * @param array<string, mixed> $portfolio
 * @return array<int, string>
 */
function ce_uncertainty_build_portfolio_insights(array $portfolio, array $lang = []): array
{
    $insights = [];
    $meta = (array) ($portfolio['insights_meta'] ?? []);
    $buckets = (array) ($portfolio['probability_buckets'] ?? []);
    $n = (int) (($portfolio['summary']['risks_simulated'] ?? 0));

    $false_pct = (float) ($meta['false_security_pct_of_det_ok'] ?? 0);
    if ($false_pct > 0) {
        $insights[] = sprintf(
            $lang['CEPortfolioInsightFalseSecurity'] ?? '%s%% of risks that appear safe under deterministic models are at risk under uncertainty.',
            number_format($false_pct, 0)
        );
    }

    $high_tail = (int) ($meta['high_tail_count'] ?? 0);
    if ($high_tail > 0) {
        $insights[] = sprintf(
            $lang['CEPortfolioInsightTail'] ?? '%d risk(s) show high tail risk (>3× target), indicating potential extreme loss scenarios.',
            $high_tail
        );
    }

    $at_risk_pct = (float) ($buckets['pct_at_risk'] ?? 0);
    if ($at_risk_pct >= 20 && $n > 0) {
        $insights[] = sprintf(
            $lang['CEPortfolioInsightAtRisk'] ?? '%s%% of simulated risks have <50%% probability of meeting target.',
            number_format($at_risk_pct, 0)
        );
    }

    if ($insights === [] && $n > 0) {
        $insights[] = $lang['CEPortfolioInsightStable']
            ?? 'Portfolio uncertainty profile is broadly aligned with deterministic targets.';
    }

    return $insights;
}
