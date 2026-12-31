<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

namespace Mvp;

/**
 * MVP helpers — output escaping, org lookups, request/JSON helpers.
 */

function esc($value): string
{
    return \htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * @return array<int, array{id:int, name:string}>
 */
function centers(): array
{
    try {
        $db = \db_open();
        $rows = $db->query('SELECT id, name FROM centers ORDER BY name ASC')->fetchAll(\PDO::FETCH_ASSOC);
        \db_close($db);
        $out = [];
        foreach ($rows ?: [] as $r) {
            $out[] = ['id' => (int) $r['id'], 'name' => (string) $r['name']];
        }
        return $out;
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * Read-only team list enriched with parent center metadata.
 *
 * @return array<int, array{id:int, name:string, center_id:?int, center_name:string}>
 */
function teams(): array
{
    try {
        $db = \db_open();
        $rows = $db->query(
            'SELECT t.value AS id, t.name, t.center_id, c.name AS center_name
             FROM team t
             LEFT JOIN centers c ON c.id = t.center_id
             ORDER BY c.name ASC, t.name ASC'
        )->fetchAll(\PDO::FETCH_ASSOC);
        \db_close($db);
        $out = [];
        foreach ($rows ?: [] as $r) {
            $out[] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'center_id' => isset($r['center_id']) ? (int) $r['center_id'] : null,
                'center_name' => (string) ($r['center_name'] ?? ''),
            ];
        }
        return $out;
    } catch (\Throwable $e) {
        $rows = \get_all_teams();
        $out = [];
        foreach ($rows ?: [] as $r) {
            $out[] = [
                'id' => (int) $r['value'],
                'name' => (string) $r['name'],
                'center_id' => isset($r['center_id']) ? (int) $r['center_id'] : null,
                'center_name' => '',
            ];
        }
        return $out;
    }
}

/**
 * Find a team name by id from the cached dropdown list.
 */
function teamName(int $teamId, ?array $teamList = null): string
{
    $list = $teamList ?? teams();
    foreach ($list as $t) {
        if ($t['id'] === $teamId) {
            return $t['name'];
        }
    }
    return '#' . $teamId;
}

/**
 * Parse POST body from either form-encoded POST or JSON payload.
 *
 * @return array<string, mixed>
 */
function requestInput(): array
{
    if (!empty($_POST)) {
        return $_POST;
    }
    $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    if (stripos($contentType, 'application/json') !== false) {
        $raw = (string) file_get_contents('php://input');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
    }
    return [];
}

/**
 * Emit a JSON response and stop.
 */
function jsonOut($data, int $status = 200): void
{
    while (\ob_get_level() > 0) {
        \ob_end_clean();
    }
    \http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
