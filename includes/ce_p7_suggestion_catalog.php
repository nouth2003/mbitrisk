<?php

declare(strict_types=1);

require_once __DIR__ . '/ce_iso_control_library.php';

/**
 * P7 — Deterministic control pattern catalog (ISO / CIS / INTERNAL seeds).
 */

const CE_P7_MATCH_THRESHOLD_DEFAULT = 4;

/**
 * @return array<int, array<string, mixed>>
 */
function ce_p7_catalog_patterns(): array
{
    static $patterns = null;
    if ($patterns !== null) {
        return $patterns;
    }

    $patterns = [
        [
            'pattern_id' => 'mfa',
            'name' => 'Multi-Factor Authentication',
            'framework' => 'CIS',
            'framework_ref' => 'CIS 6.5',
            'iso_ref' => 'A.8.5',
            'control_type' => 'preventive',
            'primary_effect' => 'likelihood_reduction',
            'domains' => ['access_control', 'authentication'],
            'asset_keywords' => ['identity', 'user', 'account', 'access'],
            'threat_keywords' => ['unauthorized access', 'credential', 'authentication', 'login', 'password'],
            'vulnerability_keywords' => ['weak authentication', 'weak password', 'no mfa', 'single factor'],
            'cia_weights' => ['C' => 2, 'I' => 1, 'A' => 0],
        ],
        [
            'pattern_id' => 'siem_monitoring',
            'name' => 'SIEM / Continuous Monitoring',
            'framework' => 'ISO',
            'framework_ref' => 'A.8.16',
            'iso_ref' => 'A.8.16',
            'control_type' => 'detective',
            'primary_effect' => 'likelihood_reduction',
            'domains' => ['monitoring', 'detection', 'soc'],
            'asset_keywords' => ['network', 'server', 'cloud', 'application'],
            'threat_keywords' => ['intrusion', 'breach', 'exfiltration', 'malware', 'unauthorized'],
            'vulnerability_keywords' => ['no monitoring', 'blind spot', 'undetected'],
            'cia_weights' => ['C' => 1, 'I' => 1, 'A' => 1],
            'ce_adjust' => ['ce_l_bonus' => 0.10],
        ],
        [
            'pattern_id' => 'incident_response',
            'name' => 'Incident Response Plan',
            'framework' => 'ISO',
            'framework_ref' => 'A.5.24',
            'iso_ref' => 'A.5.24',
            'control_type' => 'corrective',
            'primary_effect' => 'impact_reduction',
            'domains' => ['incident_response', 'operational'],
            'asset_keywords' => ['operations', 'security'],
            'threat_keywords' => ['incident', 'breach', 'ransomware', 'outage'],
            'vulnerability_keywords' => ['no ir plan', 'slow response', 'unprepared'],
            'cia_weights' => ['C' => 0, 'I' => 2, 'A' => 2],
        ],
        [
            'pattern_id' => 'vuln_mgmt',
            'name' => 'Vulnerability Management',
            'framework' => 'ISO',
            'framework_ref' => 'A.8.8',
            'iso_ref' => 'A.8.8',
            'control_type' => 'preventive',
            'primary_effect' => 'likelihood_reduction',
            'domains' => ['vulnerability', 'patch'],
            'asset_keywords' => ['server', 'application', 'endpoint'],
            'threat_keywords' => ['exploit', 'vulnerability', 'unpatched'],
            'vulnerability_keywords' => ['missing patch', 'cve', 'unpatched', 'vulnerable'],
            'cia_weights' => ['C' => 1, 'I' => 2, 'A' => 1],
        ],
        [
            'pattern_id' => 'backup_recovery',
            'name' => 'Backup & Recovery',
            'framework' => 'ISO',
            'framework_ref' => 'A.8.13',
            'iso_ref' => 'A.8.13',
            'control_type' => 'corrective',
            'primary_effect' => 'impact_reduction',
            'domains' => ['backup', 'recovery'],
            'asset_keywords' => ['data', 'database', 'storage'],
            'threat_keywords' => ['ransomware', 'data loss', 'outage', 'deletion'],
            'vulnerability_keywords' => ['no backup', 'recovery', 'rto', 'rpo'],
            'cia_weights' => ['C' => 1, 'I' => 2, 'A' => 3],
            'ce_adjust' => ['ce_i_bonus' => 0.20],
        ],
        [
            'pattern_id' => 'network_segmentation',
            'name' => 'Network Segmentation / Firewall',
            'framework' => 'ISO',
            'framework_ref' => 'A.8.20',
            'iso_ref' => 'A.8.20',
            'control_type' => 'preventive',
            'primary_effect' => 'likelihood_reduction',
            'domains' => ['network_security', 'firewall'],
            'asset_keywords' => ['network', 'firewall', 'vlan'],
            'threat_keywords' => ['lateral movement', 'unauthorized access', 'network'],
            'vulnerability_keywords' => ['flat network', 'open port', 'exposed'],
            'cia_weights' => ['C' => 2, 'I' => 1, 'A' => 1],
        ],
        [
            'pattern_id' => 'access_review',
            'name' => 'Access Review & Privileged Access',
            'framework' => 'CIS',
            'framework_ref' => 'CIS 6.8',
            'iso_ref' => 'A.8.2',
            'control_type' => 'detective',
            'primary_effect' => 'likelihood_reduction',
            'domains' => ['access_control', 'privileged'],
            'asset_keywords' => ['privileged', 'admin', 'identity'],
            'threat_keywords' => ['privilege escalation', 'insider', 'unauthorized access'],
            'vulnerability_keywords' => ['excessive privilege', 'stale account', 'orphan account'],
            'cia_weights' => ['C' => 2, 'I' => 1, 'A' => 0],
        ],
        [
            'pattern_id' => 'security_policy',
            'name' => 'Information Security Policy',
            'framework' => 'ISO',
            'framework_ref' => 'A.5.1',
            'iso_ref' => 'A.5.1',
            'control_type' => 'preventive',
            'primary_effect' => 'likelihood_reduction',
            'domains' => ['governance', 'compliance'],
            'asset_keywords' => ['governance', 'policy'],
            'threat_keywords' => ['non-compliance', 'policy gap'],
            'vulnerability_keywords' => ['no policy', 'undefined process'],
            'cia_weights' => ['C' => 1, 'I' => 1, 'A' => 0],
        ],
    ];

    foreach (ce_iso_control_library() as $iso_ref => $meta) {
        $found = false;
        foreach ($patterns as $p) {
            if (($p['iso_ref'] ?? '') === $iso_ref) {
                $found = true;
                break;
            }
        }
        if ($found) {
            continue;
        }
        $patterns[] = [
            'pattern_id' => 'iso_' . strtolower(str_replace('.', '_', $iso_ref)),
            'name' => (string) ($meta['name'] ?? $iso_ref),
            'framework' => 'ISO',
            'framework_ref' => $iso_ref,
            'iso_ref' => $iso_ref,
            'control_type' => (string) ($meta['type'] ?? 'preventive'),
            'primary_effect' => in_array('I', (array) ($meta['affects'] ?? []), true) && !in_array('L', (array) ($meta['affects'] ?? []), true)
                ? 'impact_reduction' : 'likelihood_reduction',
            'domains' => (array) ($meta['categories'] ?? []),
            'asset_keywords' => (array) ($meta['categories'] ?? []),
            'threat_keywords' => (array) ($meta['maps_to_risk_categories'] ?? $meta['categories'] ?? []),
            'vulnerability_keywords' => [],
            'cia_weights' => ['C' => 1, 'I' => 1, 'A' => 1],
        ];
    }

    return $patterns;
}

/**
 * @return array<string, mixed>|null
 */
function ce_p7_pattern_by_id(string $pattern_id): ?array
{
    foreach (ce_p7_catalog_patterns() as $pattern) {
        if ((string) ($pattern['pattern_id'] ?? '') === $pattern_id) {
            return $pattern;
        }
    }

    return null;
}
