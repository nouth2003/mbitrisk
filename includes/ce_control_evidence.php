<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

const CE_EVIDENCE_DEFAULT_TTL_DAYS = 365;

/**
 * @param array<int, array<string, mixed>>|null $rows
 */
function ce_evidence_test_override(?array $rows): void
{
    if ($rows === null) {
        unset($GLOBALS['ce_evidence_test_override']);
        return;
    }
    $GLOBALS['ce_evidence_test_override'] = $rows;
}

function ce_evidence_ensure_table(): bool
{
    if (!function_exists('db_open') || !function_exists('table_exists')) {
        return false;
    }
    if (table_exists('ce_control_evidence')) {
        return true;
    }

    $db = db_open();
    $db->exec("
        CREATE TABLE IF NOT EXISTS ce_control_evidence (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            risk_id INT NULL,
            iso_control_ref VARCHAR(32) NOT NULL,
            framework_control_id INT NULL,
            evidence_type VARCHAR(64) NOT NULL DEFAULT 'document',
            title VARCHAR(255) NULL,
            last_updated DATETIME NOT NULL,
            expires_at DATETIME NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'valid',
            notes TEXT NULL,
            KEY idx_ce_evidence_risk (risk_id),
            KEY idx_ce_evidence_iso (iso_control_ref),
            KEY idx_ce_evidence_fw (framework_control_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8
    ");
    db_close($db);

    return table_exists('ce_control_evidence');
}

/**
 * Resolve evidence row status from dates.
 */
function ce_evidence_resolve_status(?string $last_updated, ?string $expires_at): string
{
    if ($last_updated === null || $last_updated === '') {
        return 'missing';
    }
    if ($expires_at !== null && $expires_at !== '') {
        $exp = strtotime($expires_at);
        if ($exp !== false && $exp < time()) {
            return 'expired';
        }
    }

    return 'valid';
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_evidence_load_for_risk(int $internal_risk_id, ?string $iso_ref = null): array
{
    if (array_key_exists('ce_evidence_test_override', $GLOBALS)) {
        $rows = (array) $GLOBALS['ce_evidence_test_override'];
        if ($iso_ref !== null) {
            $rows = array_values(array_filter($rows, static fn ($r) => ($r['control_id'] ?? $r['iso_control_ref'] ?? '') === $iso_ref));
        }

        return $rows;
    }

    if (!ce_evidence_ensure_table()) {
        return [];
    }

    $db = db_open();
    if ($iso_ref !== null) {
        $stmt = $db->prepare('
            SELECT id, risk_id, iso_control_ref, framework_control_id, evidence_type, title,
                   last_updated, expires_at, status
            FROM ce_control_evidence
            WHERE (risk_id = :rid OR risk_id IS NULL) AND iso_control_ref = :iso
            ORDER BY last_updated DESC
        ');
        $stmt->execute([':rid' => $internal_risk_id, ':iso' => $iso_ref]);
    } else {
        $stmt = $db->prepare('
            SELECT id, risk_id, iso_control_ref, framework_control_id, evidence_type, title,
                   last_updated, expires_at, status
            FROM ce_control_evidence
            WHERE risk_id = :rid OR risk_id IS NULL
            ORDER BY iso_control_ref ASC, last_updated DESC
        ');
        $stmt->execute([':rid' => $internal_risk_id]);
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $out = [];
    foreach ($rows as $row) {
        $status = ce_evidence_resolve_status(
            (string) ($row['last_updated'] ?? ''),
            isset($row['expires_at']) ? (string) $row['expires_at'] : null
        );
        $out[] = [
            'id' => (int) ($row['id'] ?? 0),
            'control_id' => (string) ($row['iso_control_ref'] ?? ''),
            'iso_control_ref' => (string) ($row['iso_control_ref'] ?? ''),
            'framework_control_id' => (int) ($row['framework_control_id'] ?? 0),
            'evidence_type' => (string) ($row['evidence_type'] ?? 'document'),
            'title' => (string) ($row['title'] ?? ''),
            'last_updated' => substr((string) ($row['last_updated'] ?? ''), 0, 10),
            'expires_at' => isset($row['expires_at']) ? substr((string) $row['expires_at'], 0, 10) : null,
            'status' => $status,
        ];
    }

    return $out;
}

/**
 * Upsert evidence record.
 */
function ce_evidence_save(
    int $internal_risk_id,
    string $iso_control_ref,
    string $evidence_type,
    ?string $title = null,
    ?int $framework_control_id = null,
    ?string $expires_at = null
): bool {
    if (!ce_evidence_ensure_table()) {
        return false;
    }

    $now = date('Y-m-d H:i:s');
    if ($expires_at === null || $expires_at === '') {
        $expires_at = date('Y-m-d H:i:s', strtotime('+' . CE_EVIDENCE_DEFAULT_TTL_DAYS . ' days'));
    }

    $db = db_open();
    $stmt = $db->prepare('
        INSERT INTO ce_control_evidence
        (risk_id, iso_control_ref, framework_control_id, evidence_type, title, last_updated, expires_at, status)
        VALUES (:rid, :iso, :fw, :type, :title, :upd, :exp, :status)
    ');
    $ok = $stmt->execute([
        ':rid' => $internal_risk_id > 0 ? $internal_risk_id : null,
        ':iso' => $iso_control_ref,
        ':fw' => $framework_control_id,
        ':type' => $evidence_type,
        ':title' => $title,
        ':upd' => $now,
        ':exp' => $expires_at,
        ':status' => 'valid',
    ]);
    db_close($db);

    return (bool) $ok;
}
