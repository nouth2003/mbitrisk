<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Request-level idempotency with execution state (PENDING / COMPLETED / FAILED).
 */

const RISK_REQUEST_STATUS_PENDING = 'PENDING';
const RISK_REQUEST_STATUS_COMPLETED = 'COMPLETED';
const RISK_REQUEST_STATUS_FAILED = 'FAILED';

function risk_request_log_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $ready = function_exists('table_exists') && table_exists('risk_request_log');

    return $ready;
}

function risk_request_log_state_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $ready = risk_request_log_schema_ready()
        && function_exists('field_exists_in_table')
        && field_exists_in_table('status', 'risk_request_log');

    return $ready;
}

/**
 * @return array<string, mixed>|null
 */
function risk_version_idempotency_lookup_row(string $request_id, int $risk_id, string $action_type): ?array
{
    if ($request_id === '' || $risk_id <= 0 || !risk_request_log_schema_ready()) {
        return null;
    }

    $cols = risk_request_log_state_columns_ready()
        ? 'result_json, status, result_hash, processed_at, updated_at'
        : 'result_json, processed_at';

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT {$cols} FROM risk_request_log
         WHERE request_id = :request_id AND risk_id = :risk_id AND action_type = :action_type
         LIMIT 1"
    );
    $stmt->bindValue(':request_id', $request_id, PDO::PARAM_STR);
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':action_type', $action_type, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row === false ? null : $row;
}

/**
 * @return array<string, mixed>|null Decoded prior COMPLETED result.
 */
function risk_version_idempotency_lookup(string $request_id, int $risk_id, string $action_type): ?array
{
    $row = risk_version_idempotency_lookup_row($request_id, $risk_id, $action_type);
    if ($row === null || empty($row['result_json'])) {
        return null;
    }

    if (risk_request_log_state_columns_ready()) {
        $status = (string) ($row['status'] ?? '');
        if ($status !== '' && $status !== RISK_REQUEST_STATUS_COMPLETED) {
            return null;
        }
    }

    $decoded = json_decode((string) $row['result_json'], true);

    return is_array($decoded) ? $decoded : null;
}

function risk_version_idempotency_result_hash(string $result_json): string
{
    return hash('sha256', $result_json);
}

function risk_version_idempotency_begin(string $request_id, int $risk_id, string $action_type): void
{
    if ($request_id === '' || $risk_id <= 0 || !risk_request_log_schema_ready()) {
        return;
    }

    $now = date('Y-m-d H:i:s');
    $db = db_open();

    if (risk_request_log_state_columns_ready()) {
        $stmt = $db->prepare(
            'INSERT INTO risk_request_log
                (request_id, risk_id, action_type, status, result_json, result_hash, processed_at, updated_at)
             VALUES
                (:request_id, :risk_id, :action_type, :status, NULL, NULL, :processed_at, :updated_at)
             ON DUPLICATE KEY UPDATE
                status = IF(status = :completed, :completed, :pending),
                updated_at = :updated_at2'
        );
        $stmt->bindValue(':request_id', $request_id, PDO::PARAM_STR);
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':action_type', $action_type, PDO::PARAM_STR);
        $stmt->bindValue(':status', RISK_REQUEST_STATUS_PENDING, PDO::PARAM_STR);
        $stmt->bindValue(':processed_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':completed', RISK_REQUEST_STATUS_COMPLETED, PDO::PARAM_STR);
        $stmt->bindValue(':pending', RISK_REQUEST_STATUS_PENDING, PDO::PARAM_STR);
        $stmt->bindValue(':updated_at2', $now, PDO::PARAM_STR);
        $stmt->execute();
    } else {
        $stmt = $db->prepare(
            'INSERT IGNORE INTO risk_request_log (request_id, risk_id, action_type, result_json, processed_at)
             VALUES (:request_id, :risk_id, :action_type, NULL, :processed_at)'
        );
        $stmt->bindValue(':request_id', $request_id, PDO::PARAM_STR);
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':action_type', $action_type, PDO::PARAM_STR);
        $stmt->bindValue(':processed_at', $now, PDO::PARAM_STR);
        $stmt->execute();
    }

    db_close($db);
}

function risk_version_idempotency_complete(string $request_id, int $risk_id, string $action_type, array $result): void
{
    if ($request_id === '' || $risk_id <= 0 || !risk_request_log_schema_ready()) {
        return;
    }

    $now = date('Y-m-d H:i:s');
    $json = json_encode($result, JSON_UNESCAPED_UNICODE);
    $hash = risk_version_idempotency_result_hash($json);
    $db = db_open();

    if (risk_request_log_state_columns_ready()) {
        $stmt = $db->prepare(
            'UPDATE risk_request_log SET
                status = :status,
                result_json = :result_json,
                result_hash = :result_hash,
                processed_at = :processed_at,
                updated_at = :updated_at
             WHERE request_id = :request_id AND risk_id = :risk_id AND action_type = :action_type'
        );
        $stmt->bindValue(':status', RISK_REQUEST_STATUS_COMPLETED, PDO::PARAM_STR);
        $stmt->bindValue(':result_json', $json, PDO::PARAM_STR);
        $stmt->bindValue(':result_hash', $hash, PDO::PARAM_STR);
        $stmt->bindValue(':processed_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':request_id', $request_id, PDO::PARAM_STR);
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':action_type', $action_type, PDO::PARAM_STR);
        $stmt->execute();
    } else {
        $stmt = $db->prepare(
            'INSERT INTO risk_request_log (request_id, risk_id, action_type, result_json, processed_at)
             VALUES (:request_id, :risk_id, :action_type, :result_json, :processed_at)
             ON DUPLICATE KEY UPDATE
                result_json = VALUES(result_json),
                processed_at = VALUES(processed_at)'
        );
        $stmt->bindValue(':request_id', $request_id, PDO::PARAM_STR);
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':action_type', $action_type, PDO::PARAM_STR);
        $stmt->bindValue(':result_json', $json, PDO::PARAM_STR);
        $stmt->bindValue(':processed_at', $now, PDO::PARAM_STR);
        $stmt->execute();
    }

    db_close($db);
}

function risk_version_idempotency_fail(string $request_id, int $risk_id, string $action_type): void
{
    if ($request_id === '' || $risk_id <= 0 || !risk_request_log_state_columns_ready()) {
        return;
    }

    $now = date('Y-m-d H:i:s');
    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE risk_request_log SET status = :status, updated_at = :updated_at
         WHERE request_id = :request_id AND risk_id = :risk_id AND action_type = :action_type'
    );
    $stmt->bindValue(':status', RISK_REQUEST_STATUS_FAILED, PDO::PARAM_STR);
    $stmt->bindValue(':updated_at', $now, PDO::PARAM_STR);
    $stmt->bindValue(':request_id', $request_id, PDO::PARAM_STR);
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':action_type', $action_type, PDO::PARAM_STR);
    $stmt->execute();
    db_close($db);
}

/**
 * Execute orchestrator action once per (request_id, risk_id, action_type).
 * PENDING rows re-run; COMPLETED rows return cache; FAILED rows allow retry.
 *
 * @param callable(): array<string, mixed> $executor
 * @return array<string, mixed>
 */
function risk_version_idempotency_execute(
    string $request_id,
    int $risk_id,
    string $action_type,
    callable $executor
): array {
    if (!function_exists('risk_version_observability_increment')) {
        require_once realpath(__DIR__ . '/risk_version_observability.php');
    }

    if (risk_request_log_state_columns_ready()) {
        $row = risk_version_idempotency_lookup_row($request_id, $risk_id, $action_type);
        if ($row !== null) {
            $status = (string) ($row['status'] ?? '');
            if ($status === RISK_REQUEST_STATUS_COMPLETED && !empty($row['result_json'])) {
                $decoded = json_decode((string) $row['result_json'], true);
                if (is_array($decoded)) {
                    risk_version_observability_increment('idempotent_skips');
                    $decoded['idempotent_replay'] = true;
                    $decoded['idempotency_status'] = RISK_REQUEST_STATUS_COMPLETED;

                    return $decoded;
                }
            }
        }

        risk_version_idempotency_begin($request_id, $risk_id, $action_type);

        try {
            $result = $executor();
            $success = !isset($result['success']) || !empty($result['success']);
            if ($success) {
                risk_version_idempotency_complete($request_id, $risk_id, $action_type, $result);
                $result['idempotency_status'] = RISK_REQUEST_STATUS_COMPLETED;
            } else {
                risk_version_idempotency_fail($request_id, $risk_id, $action_type);
                $result['idempotency_status'] = RISK_REQUEST_STATUS_FAILED;
            }

            return $result;
        } catch (Throwable $e) {
            risk_version_idempotency_fail($request_id, $risk_id, $action_type);
            throw $e;
        }
    }

    $cached = risk_version_idempotency_lookup($request_id, $risk_id, $action_type);
    if ($cached !== null) {
        risk_version_observability_increment('idempotent_skips');
        $cached['idempotent_replay'] = true;

        return $cached;
    }

    risk_version_idempotency_begin($request_id, $risk_id, $action_type);
    $result = $executor();
    if (!isset($result['success']) || !empty($result['success'])) {
        risk_version_idempotency_complete($request_id, $risk_id, $action_type, $result);
    }

    return $result;
}
