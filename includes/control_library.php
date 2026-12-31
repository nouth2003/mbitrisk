<?php

declare(strict_types=1);

/**
 * Real Control Library — ISO 27001 / NIST mapped controls (read-only).
 *
 * Provides reusable control definitions with CE profiles for optimization,
 * target gap analysis, and Monte Carlo simulation. No DB writes.
 */

const CONTROL_LIBRARY_VERSION = 'control_library_v1';
const CONTROL_LIBRARY_DEFAULT_POOL_LIMIT = 15;

/** @var array<int, array<string, mixed>>|null */
$GLOBALS['control_library_catalog_cache'] = null;

/**
 * Full catalog (static seed set ~40 controls).
 *
 * @return array<int, array<string, mixed>>
 */
function control_library_get_catalog(): array
{
    if ($GLOBALS['control_library_catalog_cache'] !== null) {
        return $GLOBALS['control_library_catalog_cache'];
    }

    $catalog = array_merge(
        control_library_iso_access_controls(),
        control_library_iso_crypto_controls(),
        control_library_iso_operations_controls(),
        control_library_iso_communications_controls(),
        control_library_iso_incident_controls(),
        control_library_nist_supplement_controls()
    );

    $normalized = [];
    foreach ($catalog as $row) {
        $normalized[] = control_library_normalize_control($row);
    }

    $GLOBALS['control_library_catalog_cache'] = $normalized;

    return $normalized;
}

/**
 * @return array<int, array<string, mixed>>
 */
function get_all_controls(): array
{
    return control_library_get_catalog();
}

/**
 * @return array<int, array<string, mixed>>
 */
function get_controls_by_domain(string $domain): array
{
    $needle = strtolower(trim($domain));

    return array_values(array_filter(
        get_all_controls(),
        static fn (array $c) => strtolower((string) ($c['domain'] ?? '')) === $needle
            || strtolower((string) ($c['nist_domain'] ?? '')) === $needle
    ));
}

/**
 * @return array<int, array<string, mixed>>
 */
function get_controls_by_tag(string $tag): array
{
    $needle = strtolower(trim($tag));

    return array_values(array_filter(
        get_all_controls(),
        static function (array $c) use ($needle): bool {
            foreach ((array) ($c['tags'] ?? []) as $t) {
                if (strtolower((string) $t) === $needle) {
                    return true;
                }
            }

            return false;
        }
    ));
}

/**
 * @return array<int, array<string, mixed>>
 */
function get_controls_by_framework(string $framework): array
{
    $needle = strtolower(trim($framework));

    return array_values(array_filter(
        get_all_controls(),
        static fn (array $c) => strtolower((string) ($c['framework'] ?? '')) === $needle
    ));
}

/**
 * Relevant controls for a risk (keyword + CIA heuristic matching).
 *
 * @param int|string|array<string, mixed> $risk Risk id or preloaded row
 * @param array<string, mixed> $options limit, min_score
 * @return array<int, array<string, mixed>>
 */
function get_controls_for_risk($risk, array $options = []): array
{
    $limit = max(1, min(50, (int) ($options['limit'] ?? CONTROL_LIBRARY_DEFAULT_POOL_LIMIT)));
    $min_score = (float) ($options['min_score'] ?? 0.5);
    $context = control_library_resolve_risk_context($risk);
    $keywords = control_library_extract_risk_keywords($context);

    $scored = [];
    foreach (get_all_controls() as $control) {
        $score = control_library_match_score($control, $keywords, $context);
        if ($score >= $min_score) {
            $scored[] = ['control' => $control, 'score' => $score];
        }
    }

    usort($scored, static fn (array $a, array $b) => ($b['score'] <=> $a['score']) ?: strcmp((string) $a['control']['control_id'], (string) $b['control']['control_id']));

    if ($scored === []) {
        $fallback = get_all_controls();
        usort($fallback, static fn (array $a, array $b) => control_library_relevance_rank($b, $context) <=> control_library_relevance_rank($a, $context));

        return array_slice($fallback, 0, $limit);
    }

    $result = [];
    foreach (array_slice($scored, 0, $limit) as $row) {
        $ctrl = (array) $row['control'];
        $ctrl['match_score'] = round((float) $row['score'], 2);
        $result[] = $ctrl;
    }

    return $result;
}

/**
 * Convert library control to optimizer / Monte Carlo candidate shape.
 *
 * @param array<string, mixed> $control
 * @return array<string, mixed>
 */
function control_library_to_optimizer_candidate(array $control): array
{
    $profile = (array) ($control['ce_profile'] ?? []);
    $ce_l = (float) ($profile['ce_l'] ?? 0);
    $ce_i = (float) ($profile['ce_i'] ?? 0);
    $confidence = (float) ($profile['confidence'] ?? 0.80);

    return [
        'id' => (string) ($control['control_id'] ?? ''),
        'control_id' => (string) ($control['control_id'] ?? ''),
        'name' => (string) ($control['name'] ?? ''),
        'label' => (string) ($control['name'] ?? $control['control_id'] ?? ''),
        'framework' => (string) ($control['framework'] ?? ''),
        'domain' => (string) ($control['domain'] ?? ''),
        'ce_l' => $ce_l,
        'ce_i' => $ce_i,
        'confidence' => $confidence,
        'cost_score' => control_library_cost_score($control),
        'control_type' => (string) ($control['control_type'] ?? 'preventive'),
        'nist_mapping' => (array) ($control['nist_mapping'] ?? []),
        'tags' => (array) ($control['tags'] ?? []),
        'implementation_cost' => (string) ($control['implementation_cost'] ?? 'medium'),
        'automation_level' => (string) ($control['automation_level'] ?? 'partial'),
        'explanation' => control_library_explain($control),
        'synthetic' => false,
        'library' => true,
        'impact_level' => control_library_impact_level($ce_l, $ce_i),
    ];
}

/**
 * Human-readable explanation for a control.
 *
 * @param array<string, mixed> $control
 */
function control_library_explain(array $control): string
{
    $name = (string) ($control['name'] ?? 'This control');
    $type = (string) ($control['control_type'] ?? 'preventive');
    $custom = trim((string) ($control['explanation'] ?? ''));
    if ($custom !== '') {
        return $custom;
    }

    return match ($type) {
        'detective' => "{$name} improves detection capability, reducing time-to-discover and limiting impact escalation.",
        'corrective' => "{$name} reduces impact by enabling recovery and continuity after incidents occur.",
        default => "{$name} reduces likelihood of adverse events through proactive preventive measures.",
    };
}

/**
 * CE profile from control type (preventive / detective / corrective).
 *
 * @return array{ce_l: float, ce_i: float, confidence: float}
 */
function control_library_ce_from_type(string $type, float $base_l = 0.20, float $base_i = 0.20, float $confidence = 0.80): array
{
    $type = strtolower(trim($type));

    if ($type === 'detective') {
        return [
            'ce_l' => round(min(0.99, max(0.01, $base_l * 0.75 + 0.10)), 4),
            'ce_i' => round(min(0.99, max(0.01, $base_i * 0.50 + 0.10)), 4),
            'confidence' => round($confidence, 2),
        ];
    }
    if ($type === 'corrective') {
        return [
            'ce_l' => round(min(0.99, max(0.01, $base_l * 0.25 + 0.05)), 4),
            'ce_i' => round(min(0.99, max(0.01, $base_i * 1.50 + 0.15)), 4),
            'confidence' => round(max(0.5, $confidence - 0.05), 2),
        ];
    }

    return [
        'ce_l' => round(min(0.99, max(0.01, $base_l * 1.25 + 0.10)), 4),
        'ce_i' => round(min(0.99, max(0.01, $base_i * 0.50 + 0.05)), 4),
        'confidence' => round($confidence, 2),
    ];
}

function control_library_cost_score(array $control): float
{
    $map = ['low' => 0.6, 'medium' => 1.0, 'high' => 1.5];
    $cost_key = strtolower((string) ($control['implementation_cost'] ?? 'medium'));
    $mult = $map[$cost_key] ?? 1.0;
    $profile = (array) ($control['ce_profile'] ?? []);

    return round(((float) ($profile['ce_l'] ?? 0) + (float) ($profile['ce_i'] ?? 0)) * $mult, 4);
}

function control_library_impact_level(float $ce_l, float $ce_i): string
{
    $total = $ce_l + $ce_i;
    if ($total >= 0.50) {
        return 'high';
    }
    if ($total >= 0.25) {
        return 'medium';
    }

    return 'low';
}

/**
 * Lookup control by id.
 */
function control_library_get_by_id(string $control_id): ?array
{
    foreach (get_all_controls() as $control) {
        if ((string) ($control['control_id'] ?? '') === $control_id) {
            return $control;
        }
    }

    return null;
}

/**
 * Simulate impact of selected library controls (read-only, in-memory).
 *
 * @param int|string $risk_id
 * @param array<int, string> $control_ids
 * @param array<string, mixed> $options
 * @return array<string, mixed>|false
 */
function control_library_simulate_selection($risk_id, array $control_ids, array $options = [])
{
    $candidates = [];
    foreach ($control_ids as $cid) {
        $ctrl = control_library_get_by_id((string) $cid);
        if ($ctrl !== null) {
            $candidates[] = control_library_to_optimizer_candidate($ctrl);
        }
    }
    if ($candidates === []) {
        return false;
    }

    if (!function_exists('optimize_controls_for_risk')) {
        require_once __DIR__ . '/control_optimization_engine.php';
    }

    return optimize_controls_for_risk($risk_id, array_merge($options, [
        'control_candidates' => $candidates,
        'max_controls' => count($candidates),
    ]));
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function control_library_normalize_control(array $row): array
{
    $type = (string) ($row['control_type'] ?? 'preventive');
    $profile = (array) ($row['ce_profile'] ?? []);
    if ($profile === [] && isset($row['ce_l'])) {
        $profile = control_library_ce_from_type(
            $type,
            (float) ($row['ce_l'] ?? 0.2),
            (float) ($row['ce_i'] ?? 0.2),
            (float) ($row['confidence'] ?? 0.8)
        );
    }

    $profile['ce_l'] = round(max(0.01, min(0.99, (float) ($profile['ce_l'] ?? 0.01))), 4);
    $profile['ce_i'] = round(max(0.01, min(0.99, (float) ($profile['ce_i'] ?? 0.01))), 4);
    $profile['confidence'] = round(max(0.5, min(1.0, (float) ($profile['confidence'] ?? 0.80))), 2);

    return [
        'control_id' => (string) ($row['control_id'] ?? ''),
        'name' => (string) ($row['name'] ?? ''),
        'framework' => (string) ($row['framework'] ?? 'ISO27001'),
        'domain' => (string) ($row['domain'] ?? ''),
        'nist_domain' => (string) ($row['nist_domain'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
        'ce_profile' => $profile,
        'tags' => array_values(array_map('strval', (array) ($row['tags'] ?? []))),
        'nist_mapping' => array_values(array_map('strval', (array) ($row['nist_mapping'] ?? []))),
        'implementation_cost' => (string) ($row['implementation_cost'] ?? 'medium'),
        'automation_level' => (string) ($row['automation_level'] ?? 'partial'),
        'control_type' => $type,
        'explanation' => (string) ($row['explanation'] ?? ''),
        'extensibility' => [
            'custom_controls' => true,
            'industry_profiles' => false,
            'control_dependencies' => false,
        ],
    ];
}

/**
 * @param int|string|array<string, mixed> $risk
 * @return array<string, mixed>
 */
function control_library_resolve_risk_context($risk): array
{
    if (is_array($risk)) {
        return $risk;
    }

    $id = (int) $risk;
    if ($id <= 0) {
        return [];
    }

    if (function_exists('get_risk_by_id')) {
        $row = get_risk_by_id($id);
        if (is_array($row)) {
            return $row;
        }
    }

    return ['id' => $id];
}

/**
 * @param array<string, mixed> $context
 * @return array<int, string>
 */
function control_library_extract_risk_keywords(array $context): array
{
    $text = strtolower(implode(' ', array_filter([
        (string) ($context['subject'] ?? ''),
        (string) ($context['notes'] ?? ''),
        (string) ($context['category'] ?? ''),
        (string) ($context['risk_tags'] ?? ''),
    ])));

    $keywords = [];
    $vocab = [
        'access', 'authentication', 'authorization', 'identity', 'mfa', 'password',
        'encrypt', 'crypto', 'tls', 'ssl', 'certificate',
        'backup', 'recovery', 'continuity', 'availability',
        'incident', 'breach', 'response', 'forensic',
        'log', 'monitor', 'audit', 'siem', 'detection',
        'network', 'firewall', 'segmentation', 'communication',
        'malware', 'patch', 'vulnerability', 'change',
        'data', 'privacy', 'confidential', 'integrity',
        'vendor', 'third-party', 'cloud',
    ];
    foreach ($vocab as $word) {
        if (str_contains($text, $word)) {
            $keywords[] = $word;
        }
    }

    if (!empty($context['confidentiality_impact']) && (int) $context['confidentiality_impact'] >= 3) {
        $keywords[] = 'confidential';
        $keywords[] = 'encrypt';
    }
    if (!empty($context['integrity_impact']) && (int) $context['integrity_impact'] >= 3) {
        $keywords[] = 'integrity';
        $keywords[] = 'log';
    }
    if (!empty($context['availability_impact']) && (int) $context['availability_impact'] >= 3) {
        $keywords[] = 'availability';
        $keywords[] = 'backup';
    }

    return array_values(array_unique($keywords));
}

/**
 * @param array<string, mixed> $control
 * @param array<int, string> $keywords
 * @param array<string, mixed> $context
 */
function control_library_match_score(array $control, array $keywords, array $context): float
{
    if ($keywords === []) {
        return control_library_relevance_rank($control, $context) / 10.0;
    }

    $score = 0.0;
    $tags = array_map('strtolower', (array) ($control['tags'] ?? []));
    $name = strtolower((string) ($control['name'] ?? ''));
    $desc = strtolower((string) ($control['description'] ?? ''));

    foreach ($keywords as $kw) {
        foreach ($tags as $tag) {
            if ($tag === $kw || str_contains($tag, $kw) || str_contains($kw, $tag)) {
                $score += 2.0;
            }
        }
        if (str_contains($name, $kw) || str_contains($desc, $kw)) {
            $score += 1.5;
        }
    }

    $score += control_library_relevance_rank($control, $context) * 0.1;

    return $score;
}

/**
 * @param array<string, mixed> $control
 * @param array<string, mixed> $context
 */
function control_library_relevance_rank(array $control, array $context): float
{
    $profile = (array) ($control['ce_profile'] ?? []);
    $rank = (float) ($profile['ce_l'] ?? 0) + (float) ($profile['ce_i'] ?? 0);
    $type = (string) ($control['control_type'] ?? '');
    if ($type === 'preventive') {
        $rank += 0.05;
    }

    return $rank;
}

/**
 * Build a control record helper.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function control_library_define(array $row): array
{
    $type = (string) ($row['control_type'] ?? 'preventive');
    $profile = (array) ($row['ce_profile'] ?? []);
    if ($profile === []) {
        $profile = control_library_ce_from_type(
            $type,
            (float) ($row['base_ce_l'] ?? 0.20),
            (float) ($row['base_ce_i'] ?? 0.20),
            (float) ($row['confidence'] ?? 0.80)
        );
    }
    $row['ce_profile'] = $profile;
    unset($row['base_ce_l'], $row['base_ce_i'], $row['confidence']);

    return $row;
}

/** @return array<int, array<string, mixed>> */
function control_library_iso_access_controls(): array
{
    return [
        control_library_define([
            'control_id' => 'ISO_A.9.2.1', 'name' => 'User registration and de-registration',
            'framework' => 'ISO27001', 'domain' => 'Access Control', 'nist_domain' => 'AC',
            'control_type' => 'preventive', 'implementation_cost' => 'low', 'automation_level' => 'partial',
            'tags' => ['access', 'identity', 'onboarding'], 'nist_mapping' => ['AC-2'],
            'description' => 'Formal user provisioning and de-provisioning processes.',
            'ce_profile' => ['ce_l' => 0.22, 'ce_i' => 0.08, 'confidence' => 0.85],
            'explanation' => 'User lifecycle management reduces likelihood of unauthorized access from stale accounts.',
        ]),
        control_library_define([
            'control_id' => 'ISO_A.9.2.2', 'name' => 'User access provisioning',
            'framework' => 'ISO27001', 'domain' => 'Access Control', 'nist_domain' => 'AC',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'partial',
            'tags' => ['access', 'authorization', 'rbac'], 'nist_mapping' => ['AC-2', 'AC-3'],
            'description' => 'Grant access based on business need and least privilege.',
            'ce_profile' => ['ce_l' => 0.28, 'ce_i' => 0.10, 'confidence' => 0.82],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.9.4.2', 'name' => 'Secure log-on procedures',
            'framework' => 'ISO27001', 'domain' => 'Access Control', 'nist_domain' => 'IA',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['authentication', 'identity', 'logon'], 'nist_mapping' => ['IA-2', 'AC-7'],
            'description' => 'Secure authentication for system log-on.',
            'ce_profile' => ['ce_l' => 0.30, 'ce_i' => 0.08, 'confidence' => 0.84],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.9.4.3', 'name' => 'Password management system',
            'framework' => 'ISO27001', 'domain' => 'Access Control', 'nist_domain' => 'IA',
            'control_type' => 'preventive', 'implementation_cost' => 'low', 'automation_level' => 'automated',
            'tags' => ['authentication', 'password', 'identity'], 'nist_mapping' => ['IA-5'],
            'description' => 'Enforce strong password policies and secure storage.',
            'ce_profile' => ['ce_l' => 0.25, 'ce_i' => 0.06, 'confidence' => 0.88],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.9.4.4', 'name' => 'Use of privileged utility programs',
            'framework' => 'ISO27001', 'domain' => 'Access Control', 'nist_domain' => 'AC',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'partial',
            'tags' => ['access', 'privilege', 'admin'], 'nist_mapping' => ['AC-6', 'AC-3'],
            'description' => 'Restrict and monitor privileged utility usage.',
            'ce_profile' => ['ce_l' => 0.32, 'ce_i' => 0.12, 'confidence' => 0.80],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.9.4.5', 'name' => 'Access control to program source code',
            'framework' => 'ISO27001', 'domain' => 'Access Control', 'nist_domain' => 'AC',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'manual',
            'tags' => ['access', 'development', 'source-code'], 'nist_mapping' => ['AC-3', 'CM-5'],
            'description' => 'Limit access to source code repositories.',
            'ce_profile' => ['ce_l' => 0.20, 'ce_i' => 0.15, 'confidence' => 0.78],
        ]),
        control_library_define([
            'control_id' => 'NIST_MFA', 'name' => 'Multi-factor authentication (MFA)',
            'framework' => 'NIST800-53', 'domain' => 'Identification & Authentication', 'nist_domain' => 'IA',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['authentication', 'identity', 'mfa'], 'nist_mapping' => ['IA-2(1)', 'IA-2(2)'],
            'description' => 'Require multiple authentication factors for sensitive access.',
            'ce_profile' => ['ce_l' => 0.35, 'ce_i' => 0.10, 'confidence' => 0.86],
            'explanation' => 'MFA significantly reduces likelihood of unauthorized access by requiring multiple authentication factors.',
        ]),
        control_library_define([
            'control_id' => 'NIST_AC_PAM', 'name' => 'Privileged access management (PAM)',
            'framework' => 'NIST800-53', 'domain' => 'Access Control', 'nist_domain' => 'AC',
            'control_type' => 'preventive', 'implementation_cost' => 'high', 'automation_level' => 'automated',
            'tags' => ['access', 'privilege', 'pam'], 'nist_mapping' => ['AC-2(11)', 'AC-6'],
            'description' => 'Vault, rotate, and monitor privileged credentials.',
            'ce_profile' => ['ce_l' => 0.38, 'ce_i' => 0.14, 'confidence' => 0.82],
        ]),
    ];
}

/** @return array<int, array<string, mixed>> */
function control_library_iso_crypto_controls(): array
{
    return [
        control_library_define([
            'control_id' => 'ISO_A.10.1.1', 'name' => 'Policy on the use of cryptographic controls',
            'framework' => 'ISO27001', 'domain' => 'Cryptography', 'nist_domain' => 'SC',
            'control_type' => 'preventive', 'implementation_cost' => 'low', 'automation_level' => 'manual',
            'tags' => ['crypto', 'policy', 'encrypt'], 'nist_mapping' => ['SC-13'],
            'description' => 'Define approved cryptographic algorithms and key management.',
            'ce_profile' => ['ce_l' => 0.12, 'ce_i' => 0.18, 'confidence' => 0.80],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.10.1.2', 'name' => 'Key management',
            'framework' => 'ISO27001', 'domain' => 'Cryptography', 'nist_domain' => 'SC',
            'control_type' => 'preventive', 'implementation_cost' => 'high', 'automation_level' => 'automated',
            'tags' => ['crypto', 'keys', 'encrypt'], 'nist_mapping' => ['SC-12', 'SC-13'],
            'description' => 'Protect cryptographic keys throughout their lifecycle.',
            'ce_profile' => ['ce_l' => 0.18, 'ce_i' => 0.28, 'confidence' => 0.79],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.13.2.1', 'name' => 'Information transfer policies and procedures',
            'framework' => 'ISO27001', 'domain' => 'Cryptography', 'nist_domain' => 'SC',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'partial',
            'tags' => ['encrypt', 'tls', 'data-transfer'], 'nist_mapping' => ['SC-8', 'SC-13'],
            'description' => 'Protect information in transit with approved protocols.',
            'ce_profile' => ['ce_l' => 0.15, 'ce_i' => 0.30, 'confidence' => 0.83],
        ]),
        control_library_define([
            'control_id' => 'NIST_SC_ENCRYPTION', 'name' => 'Data encryption at rest',
            'framework' => 'NIST800-53', 'domain' => 'Cryptography', 'nist_domain' => 'SC',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['encrypt', 'confidential', 'data'], 'nist_mapping' => ['SC-28'],
            'description' => 'Encrypt sensitive data stored on systems and media.',
            'ce_profile' => ['ce_l' => 0.10, 'ce_i' => 0.35, 'confidence' => 0.85],
            'explanation' => 'Encryption at rest limits impact of data exposure even if perimeter controls fail.',
        ]),
        control_library_define([
            'control_id' => 'NIST_SC_TLS', 'name' => 'TLS for data in transit',
            'framework' => 'NIST800-53', 'domain' => 'Cryptography', 'nist_domain' => 'SC',
            'control_type' => 'preventive', 'implementation_cost' => 'low', 'automation_level' => 'automated',
            'tags' => ['tls', 'ssl', 'network', 'encrypt'], 'nist_mapping' => ['SC-8', 'SC-23'],
            'description' => 'Enforce TLS 1.2+ for all sensitive communications.',
            'ce_profile' => ['ce_l' => 0.12, 'ce_i' => 0.28, 'confidence' => 0.87],
        ]),
    ];
}

/** @return array<int, array<string, mixed>> */
function control_library_iso_operations_controls(): array
{
    return [
        control_library_define([
            'control_id' => 'ISO_A.12.1.2', 'name' => 'Change management',
            'framework' => 'ISO27001', 'domain' => 'Operations Security', 'nist_domain' => 'CM',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'partial',
            'tags' => ['change', 'operations', 'patch'], 'nist_mapping' => ['CM-3', 'CM-4'],
            'description' => 'Control changes to production systems and applications.',
            'ce_profile' => ['ce_l' => 0.22, 'ce_i' => 0.18, 'confidence' => 0.81],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.12.2.1', 'name' => 'Controls against malware',
            'framework' => 'ISO27001', 'domain' => 'Operations Security', 'nist_domain' => 'SI',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['malware', 'endpoint', 'operations'], 'nist_mapping' => ['SI-3'],
            'description' => 'Deploy and maintain anti-malware on endpoints and servers.',
            'ce_profile' => ['ce_l' => 0.30, 'ce_i' => 0.12, 'confidence' => 0.84],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.12.4.1', 'name' => 'Event logging',
            'framework' => 'ISO27001', 'domain' => 'Operations Security', 'nist_domain' => 'AU',
            'control_type' => 'detective', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['log', 'audit', 'monitor'], 'nist_mapping' => ['AU-2', 'AU-3'],
            'description' => 'Record security-relevant events across systems.',
            'ce_profile' => ['ce_l' => 0.15, 'ce_i' => 0.22, 'confidence' => 0.86],
            'explanation' => 'Logging and monitoring improves detection and limits impact through faster response.',
        ]),
        control_library_define([
            'control_id' => 'ISO_A.12.4.3', 'name' => 'Administrator and operator logs',
            'framework' => 'ISO27001', 'domain' => 'Operations Security', 'nist_domain' => 'AU',
            'control_type' => 'detective', 'implementation_cost' => 'low', 'automation_level' => 'automated',
            'tags' => ['log', 'admin', 'monitor'], 'nist_mapping' => ['AU-9', 'AU-12'],
            'description' => 'Protect and review privileged activity logs.',
            'ce_profile' => ['ce_l' => 0.18, 'ce_i' => 0.20, 'confidence' => 0.85],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.12.6.1', 'name' => 'Management of technical vulnerabilities',
            'framework' => 'ISO27001', 'domain' => 'Operations Security', 'nist_domain' => 'SI',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'partial',
            'tags' => ['vulnerability', 'patch', 'operations'], 'nist_mapping' => ['SI-2', 'RA-5'],
            'description' => 'Identify, assess, and remediate technical vulnerabilities.',
            'ce_profile' => ['ce_l' => 0.28, 'ce_i' => 0.15, 'confidence' => 0.80],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.12.7.1', 'name' => 'Information systems audit controls',
            'framework' => 'ISO27001', 'domain' => 'Operations Security', 'nist_domain' => 'AU',
            'control_type' => 'detective', 'implementation_cost' => 'low', 'automation_level' => 'partial',
            'tags' => ['audit', 'log', 'compliance'], 'nist_mapping' => ['AU-6'],
            'description' => 'Audit trails for operational and security activities.',
            'ce_profile' => ['ce_l' => 0.14, 'ce_i' => 0.18, 'confidence' => 0.82],
        ]),
        control_library_define([
            'control_id' => 'NIST_SI_SIEM', 'name' => 'SIEM / centralized log monitoring',
            'framework' => 'NIST800-53', 'domain' => 'Operations Security', 'nist_domain' => 'SI',
            'control_type' => 'detective', 'implementation_cost' => 'high', 'automation_level' => 'automated',
            'tags' => ['siem', 'log', 'monitor', 'detection'], 'nist_mapping' => ['SI-4', 'AU-6'],
            'description' => 'Centralize logs and correlate events for threat detection.',
            'ce_profile' => ['ce_l' => 0.18, 'ce_i' => 0.28, 'confidence' => 0.81],
        ]),
        control_library_define([
            'control_id' => 'NIST_SI_EDR', 'name' => 'Endpoint detection and response (EDR)',
            'framework' => 'NIST800-53', 'domain' => 'Operations Security', 'nist_domain' => 'SI',
            'control_type' => 'detective', 'implementation_cost' => 'high', 'automation_level' => 'automated',
            'tags' => ['edr', 'detection', 'endpoint'], 'nist_mapping' => ['SI-4(4)', 'SI-3'],
            'description' => 'Continuous endpoint monitoring and automated response.',
            'ce_profile' => ['ce_l' => 0.22, 'ce_i' => 0.25, 'confidence' => 0.79],
        ]),
    ];
}

/** @return array<int, array<string, mixed>> */
function control_library_iso_communications_controls(): array
{
    return [
        control_library_define([
            'control_id' => 'ISO_A.13.1.1', 'name' => 'Network controls',
            'framework' => 'ISO27001', 'domain' => 'Communications Security', 'nist_domain' => 'SC',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['network', 'firewall', 'segmentation'], 'nist_mapping' => ['SC-7'],
            'description' => 'Segment and protect network perimeters and internal zones.',
            'ce_profile' => ['ce_l' => 0.26, 'ce_i' => 0.14, 'confidence' => 0.83],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.13.1.2', 'name' => 'Security of network services',
            'framework' => 'ISO27001', 'domain' => 'Communications Security', 'nist_domain' => 'SC',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'partial',
            'tags' => ['network', 'communication'], 'nist_mapping' => ['SC-7', 'SC-8'],
            'description' => 'Security requirements for network service providers.',
            'ce_profile' => ['ce_l' => 0.20, 'ce_i' => 0.16, 'confidence' => 0.80],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.13.1.3', 'name' => 'Segregation in networks',
            'framework' => 'ISO27001', 'domain' => 'Communications Security', 'nist_domain' => 'SC',
            'control_type' => 'preventive', 'implementation_cost' => 'high', 'automation_level' => 'partial',
            'tags' => ['network', 'segmentation', 'firewall'], 'nist_mapping' => ['SC-7(5)', 'AC-4'],
            'description' => 'Isolate critical systems in separate network segments.',
            'ce_profile' => ['ce_l' => 0.28, 'ce_i' => 0.18, 'confidence' => 0.78],
        ]),
        control_library_define([
            'control_id' => 'NIST_SC_WAF', 'name' => 'Web application firewall (WAF)',
            'framework' => 'NIST800-53', 'domain' => 'Communications Security', 'nist_domain' => 'SC',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['network', 'web', 'firewall'], 'nist_mapping' => ['SC-7(18)', 'SI-10'],
            'description' => 'Filter malicious web traffic at the application layer.',
            'ce_profile' => ['ce_l' => 0.32, 'ce_i' => 0.12, 'confidence' => 0.82],
        ]),
        control_library_define([
            'control_id' => 'NIST_SC_VPN', 'name' => 'Remote access VPN',
            'framework' => 'NIST800-53', 'domain' => 'Communications Security', 'nist_domain' => 'AC',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['network', 'remote', 'access'], 'nist_mapping' => ['AC-17', 'SC-8'],
            'description' => 'Secure remote connectivity with encrypted tunnels.',
            'ce_profile' => ['ce_l' => 0.24, 'ce_i' => 0.14, 'confidence' => 0.84],
        ]),
    ];
}

/** @return array<int, array<string, mixed>> */
function control_library_iso_incident_controls(): array
{
    return [
        control_library_define([
            'control_id' => 'ISO_A.16.1.1', 'name' => 'Responsibilities and procedures (incident mgmt)',
            'framework' => 'ISO27001', 'domain' => 'Incident Management', 'nist_domain' => 'IR',
            'control_type' => 'corrective', 'implementation_cost' => 'low', 'automation_level' => 'manual',
            'tags' => ['incident', 'response', 'procedure'], 'nist_mapping' => ['IR-1', 'IR-8'],
            'description' => 'Documented incident response roles and procedures.',
            'ce_profile' => ['ce_l' => 0.08, 'ce_i' => 0.30, 'confidence' => 0.80],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.16.1.2', 'name' => 'Reporting information security events',
            'framework' => 'ISO27001', 'domain' => 'Incident Management', 'nist_domain' => 'IR',
            'control_type' => 'detective', 'implementation_cost' => 'low', 'automation_level' => 'partial',
            'tags' => ['incident', 'reporting', 'detection'], 'nist_mapping' => ['IR-4', 'IR-6'],
            'description' => 'Channels for reporting security events promptly.',
            'ce_profile' => ['ce_l' => 0.12, 'ce_i' => 0.22, 'confidence' => 0.83],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.16.1.4', 'name' => 'Assessment of information security events',
            'framework' => 'ISO27001', 'domain' => 'Incident Management', 'nist_domain' => 'IR',
            'control_type' => 'detective', 'implementation_cost' => 'medium', 'automation_level' => 'partial',
            'tags' => ['incident', 'triage', 'forensic'], 'nist_mapping' => ['IR-4', 'IR-5'],
            'description' => 'Triage and classify security events for response.',
            'ce_profile' => ['ce_l' => 0.14, 'ce_i' => 0.26, 'confidence' => 0.79],
        ]),
        control_library_define([
            'control_id' => 'ISO_A.17.1.2', 'name' => 'Implementing information security continuity',
            'framework' => 'ISO27001', 'domain' => 'Incident Management', 'nist_domain' => 'CP',
            'control_type' => 'corrective', 'implementation_cost' => 'high', 'automation_level' => 'partial',
            'tags' => ['continuity', 'recovery', 'availability'], 'nist_mapping' => ['CP-2', 'CP-10'],
            'description' => 'Maintain security during disruption and recovery.',
            'ce_profile' => ['ce_l' => 0.06, 'ce_i' => 0.38, 'confidence' => 0.76],
        ]),
        control_library_define([
            'control_id' => 'NIST_IR_PLAYBOOK', 'name' => 'Incident response playbooks',
            'framework' => 'NIST800-53', 'domain' => 'Incident Management', 'nist_domain' => 'IR',
            'control_type' => 'corrective', 'implementation_cost' => 'medium', 'automation_level' => 'partial',
            'tags' => ['incident', 'response', 'playbook'], 'nist_mapping' => ['IR-4', 'IR-8'],
            'description' => 'Predefined playbooks for common incident types.',
            'ce_profile' => ['ce_l' => 0.10, 'ce_i' => 0.32, 'confidence' => 0.81],
        ]),
        control_library_define([
            'control_id' => 'NIST_CP_BACKUP', 'name' => 'Backup and recovery systems',
            'framework' => 'NIST800-53', 'domain' => 'Incident Management', 'nist_domain' => 'CP',
            'control_type' => 'corrective', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['backup', 'recovery', 'availability'], 'nist_mapping' => ['CP-9', 'CP-10'],
            'description' => 'Regular backups with tested restore procedures.',
            'ce_profile' => ['ce_l' => 0.05, 'ce_i' => 0.40, 'confidence' => 0.88],
            'explanation' => 'Backup systems reduce impact by enabling recovery after incidents.',
        ]),
    ];
}

/** @return array<int, array<string, mixed>> */
function control_library_nist_supplement_controls(): array
{
    return [
        control_library_define([
            'control_id' => 'NIST_AC_LEAST_PRIV', 'name' => 'Least privilege enforcement',
            'framework' => 'NIST800-53', 'domain' => 'Access Control', 'nist_domain' => 'AC',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'partial',
            'tags' => ['access', 'authorization', 'rbac'], 'nist_mapping' => ['AC-6'],
            'description' => 'Grant minimum permissions required for job functions.',
            'ce_profile' => ['ce_l' => 0.26, 'ce_i' => 0.10, 'confidence' => 0.84],
        ]),
        control_library_define([
            'control_id' => 'NIST_IA_SSO', 'name' => 'Single sign-on (SSO) with federation',
            'framework' => 'NIST800-53', 'domain' => 'Identification & Authentication', 'nist_domain' => 'IA',
            'control_type' => 'preventive', 'implementation_cost' => 'high', 'automation_level' => 'automated',
            'tags' => ['authentication', 'identity', 'sso'], 'nist_mapping' => ['IA-2(8)', 'IA-8'],
            'description' => 'Centralized identity federation for enterprise applications.',
            'ce_profile' => ['ce_l' => 0.28, 'ce_i' => 0.08, 'confidence' => 0.82],
        ]),
        control_library_define([
            'control_id' => 'NIST_SI_VULN_SCAN', 'name' => 'Automated vulnerability scanning',
            'framework' => 'NIST800-53', 'domain' => 'System & Information Integrity', 'nist_domain' => 'SI',
            'control_type' => 'detective', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['vulnerability', 'scan', 'detection'], 'nist_mapping' => ['RA-5', 'SI-2'],
            'description' => 'Regular automated scans for known vulnerabilities.',
            'ce_profile' => ['ce_l' => 0.20, 'ce_i' => 0.18, 'confidence' => 0.83],
        ]),
        control_library_define([
            'control_id' => 'NIST_SI_DLP', 'name' => 'Data loss prevention (DLP)',
            'framework' => 'NIST800-53', 'domain' => 'System & Information Integrity', 'nist_domain' => 'SI',
            'control_type' => 'detective', 'implementation_cost' => 'high', 'automation_level' => 'automated',
            'tags' => ['data', 'confidential', 'detection'], 'nist_mapping' => ['SI-4', 'SC-7'],
            'description' => 'Detect and block unauthorized data exfiltration.',
            'ce_profile' => ['ce_l' => 0.16, 'ce_i' => 0.30, 'confidence' => 0.80],
        ]),
        control_library_define([
            'control_id' => 'NIST_IR_TABLETOP', 'name' => 'Incident response tabletop exercises',
            'framework' => 'NIST800-53', 'domain' => 'Incident Response', 'nist_domain' => 'IR',
            'control_type' => 'corrective', 'implementation_cost' => 'low', 'automation_level' => 'manual',
            'tags' => ['incident', 'training', 'response'], 'nist_mapping' => ['IR-3'],
            'description' => 'Regular exercises to validate incident response readiness.',
            'ce_profile' => ['ce_l' => 0.08, 'ce_i' => 0.28, 'confidence' => 0.77],
        ]),
        control_library_define([
            'control_id' => 'NIST_CP_DR_SITE', 'name' => 'Disaster recovery site',
            'framework' => 'NIST800-53', 'domain' => 'Contingency Planning', 'nist_domain' => 'CP',
            'control_type' => 'corrective', 'implementation_cost' => 'high', 'automation_level' => 'partial',
            'tags' => ['recovery', 'continuity', 'availability'], 'nist_mapping' => ['CP-7', 'CP-10'],
            'description' => 'Secondary site for failover and disaster recovery.',
            'ce_profile' => ['ce_l' => 0.04, 'ce_i' => 0.42, 'confidence' => 0.75],
        ]),
        control_library_define([
            'control_id' => 'NIST_AC_SESSION', 'name' => 'Session lock and timeout',
            'framework' => 'NIST800-53', 'domain' => 'Access Control', 'nist_domain' => 'AC',
            'control_type' => 'preventive', 'implementation_cost' => 'low', 'automation_level' => 'automated',
            'tags' => ['access', 'session', 'authentication'], 'nist_mapping' => ['AC-11', 'AC-12'],
            'description' => 'Automatic session lock after inactivity.',
            'ce_profile' => ['ce_l' => 0.18, 'ce_i' => 0.06, 'confidence' => 0.90],
        ]),
        control_library_define([
            'control_id' => 'NIST_SI_CONFIG', 'name' => 'Configuration baseline hardening',
            'framework' => 'NIST800-53', 'domain' => 'System & Information Integrity', 'nist_domain' => 'SI',
            'control_type' => 'preventive', 'implementation_cost' => 'medium', 'automation_level' => 'automated',
            'tags' => ['configuration', 'hardening', 'operations'], 'nist_mapping' => ['CM-6', 'SI-2'],
            'description' => 'Enforce secure configuration baselines (CIS/NIST).',
            'ce_profile' => ['ce_l' => 0.24, 'ce_i' => 0.14, 'confidence' => 0.85],
        ]),
    ];
}
