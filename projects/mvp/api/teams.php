<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Management MVP — Read-only Teams & Centers JSON API.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

$uid = Mvp\initSession(true);
Mvp\requireApiAccess($uid, 'project.view');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    Mvp\jsonOut(['ok' => false, 'error' => 'Method not allowed'], 405);
}

$q = mb_strtolower(trim((string) ($_GET['q'] ?? '')), 'UTF-8');
$centerFilter = isset($_GET['center_id']) && $_GET['center_id'] !== '' ? (int) $_GET['center_id'] : null;

$teams = Mvp\teams();
if ($q !== '' || $centerFilter !== null) {
    $teams = array_values(array_filter($teams, static function (array $t) use ($q, $centerFilter): bool {
        if ($centerFilter !== null && (int) ($t['center_id'] ?? 0) !== $centerFilter) {
            return false;
        }
        if ($q !== '') {
            $hay = mb_strtolower($t['name'] . ' ' . $t['center_name'], 'UTF-8');
            return mb_strpos($hay, $q, 0, 'UTF-8') !== false;
        }
        return true;
    }));
}

Mvp\jsonOut([
    'ok' => true,
    'teams' => $teams,
    'centers' => Mvp\centers(),
]);
