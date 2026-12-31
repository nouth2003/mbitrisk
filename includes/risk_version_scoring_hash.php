<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Deterministic scoring input snapshot + SHA-256 hash.
 */

require_once realpath(__DIR__ . '/risk_versions.php');
require_once realpath(__DIR__ . '/risk_version_scoring.php');

/**
 * Collect every input that influences scoring output for hash / replay.
 *
 * @return array<string, mixed>
 */
function risk_version_collect_scoring_hash_payload(int $internal_risk_id, ?array $version_row = null, $db = null): array
{
    if ($internal_risk_id <= 0) {
        return [];
    }

    $own_db = $db === null;
    if ($own_db) {
        $db = db_open();
    }

    if ($version_row === null) {
        $version_row = risk_version_get_active($internal_risk_id, $db) ?? [];
    }

    $snapshot = risk_version_snapshot_from_risk($internal_risk_id, $db);
    $ce_exists = risk_version_ce_data_exists($internal_risk_id, $db);
    $scoring_mode = (string) ($version_row['scoring_mode'] ?? ($ce_exists ? RISK_VERSION_SCORING_MODE_CE_BASED : RISK_VERSION_SCORING_MODE_LI_BASED));
    $scoring_source = (string) ($version_row['scoring_source'] ?? RISK_VERSION_SCORING_SOURCE_SYSTEM);

    $li = [
        'current_likelihood' => $version_row['current_likelihood'] ?? null,
        'current_impact' => $version_row['current_impact'] ?? null,
        'target_likelihood' => $version_row['target_likelihood'] ?? null,
        'target_impact' => $version_row['target_impact'] ?? null,
        'initial_likelihood' => $version_row['initial_likelihood'] ?? $snapshot['initial_likelihood'] ?? null,
        'initial_impact' => $version_row['initial_impact'] ?? $snapshot['initial_impact'] ?? null,
        'residual_likelihood' => $version_row['residual_likelihood'] ?? $snapshot['residual_likelihood'] ?? null,
        'residual_impact' => $version_row['residual_impact'] ?? $snapshot['residual_impact'] ?? null,
    ];

    $calculation_method = (string) ($version_row['calculation_method'] ?? '');
    $risk_mode = (string) ($version_row['risk_mode'] ?? '');
    $risk_meta = [];
    $stmt = $db->prepare('SELECT * FROM risks WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $risk = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    if ($risk !== []) {
        if ($calculation_method === '' && !empty($risk['calculation_method'])) {
            $calculation_method = (string) $risk['calculation_method'];
        }
        if ($risk_mode === '' && !empty($risk['risk_mode'])) {
            $risk_mode = (string) $risk['risk_mode'];
        }
        $risk_meta = [
            'category' => isset($risk['category']) ? (int) $risk['category'] : null,
            'source' => isset($risk['source']) ? (int) $risk['source'] : null,
            'calculation_method' => $calculation_method,
            'risk_mode' => $risk_mode,
        ];
        foreach (['confidentiality_impact', 'integrity_impact', 'availability_impact'] as $cia) {
            if (array_key_exists($cia, $risk)) {
                $risk_meta[$cia] = $risk[$cia];
            }
        }
        foreach (['risk_catalog_mapping', 'threat_catalog_mapping'] as $catalog) {
            if (!empty($risk[$catalog])) {
                $risk_meta[$catalog] = (string) $risk[$catalog];
            }
        }
    }

    if (table_exists('risk_scoring')) {
        $stmt = $db->prepare('SELECT * FROM risk_scoring WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $rs = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach (['current_likelihood', 'current_impact', 'target_likelihood', 'target_impact'] as $col) {
            if (!isset($li[$col]) || $li[$col] === null) {
                $li[$col] = $rs[$col] ?? null;
            }
        }
        if ($li['initial_likelihood'] === null) {
            $li['initial_likelihood'] = $rs['CLASSIC_likelihood'] ?? null;
        }
        if ($li['initial_impact'] === null) {
            $li['initial_impact'] = $rs['CLASSIC_impact'] ?? null;
        }
        $risk_meta['scoring_method'] = $rs['scoring_method'] ?? null;
    }

    $ce_rows = [];
    if (table_exists('risk_control_effectiveness')) {
        $stmt = $db->prepare(
            'SELECT control_id, status, effectiveness_likelihood, effectiveness_impact,
                    ce_level_l, ce_level_i, ce_source, ce_source_l, ce_source_i
             FROM risk_control_effectiveness
             WHERE risk_id = :risk_id
             ORDER BY status, control_id'
        );
        $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $ce_rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    $control_ids = [];
    if (table_exists('mitigations') && table_exists('mitigation_to_controls')) {
        $stmt = $db->prepare(
            'SELECT mtc.control_id
             FROM mitigations m
             INNER JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id
             WHERE m.risk_id = :risk_id
             ORDER BY mtc.control_id'
        );
        $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $control_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    $asset_ids = [];
    if (table_exists('risks_to_assets')) {
        $stmt = $db->prepare(
            'SELECT asset_id FROM risks_to_assets WHERE risk_id = :risk_id ORDER BY asset_id'
        );
        $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $asset_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    if ($own_db) {
        db_close($db);
    }

    return [
        'scoring_mode' => $scoring_mode,
        'scoring_source' => $scoring_source,
        'calculation_method' => $calculation_method,
        'risk_mode' => $risk_mode,
        'li' => $li,
        'risk_meta' => $risk_meta,
        'ce' => $ce_rows,
        'controls' => $control_ids,
        'assets' => $asset_ids,
    ];
}

function risk_version_compute_scoring_hash(int $internal_risk_id, ?array $version_row = null, $db = null): string
{
    $payload = risk_version_collect_scoring_hash_payload($internal_risk_id, $version_row, $db);
    if ($payload === []) {
        return '';
    }

    return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
}
