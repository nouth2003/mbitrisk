<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
     * License, v. 2.0. If a copy of the MPL was not distributed with this
     * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    /**
     * Optional vendor_risk_templates columns (older DBs may omit them).
     *
     * @param mysqli $db
     * @param string $table
     * @param string $column
     */
    function vri_has_column(mysqli $db, string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return (bool) $cache[$key];
        }
        $t = mysqli_real_escape_string($db, $table);
        $c = mysqli_real_escape_string($db, $column);
        $q = "SHOW COLUMNS FROM `{$t}` LIKE '{$c}'";
        $res = mysqli_query($db, $q);
        $cache[$key] = ($res && mysqli_num_rows($res) > 0);

        return (bool) $cache[$key];
    }

    /**
     * Extra SELECT / JOIN for template team name and template-only control fields.
     *
     * @return array{0:string,1:string} [extraSelectSql, extraJoinSql]
     */
    function vrm_risk_items_template_display_sql_fragments(mysqli $db): array
    {
        $extraSelect = '';
        $extraJoin = '';
        if (vri_has_column($db, 'vendor_risk_templates', 'implementation_team_id')) {
            $extraJoin .= ' LEFT JOIN `team` impl_team ON impl_team.`value` = rt.implementation_team_id ';
            $extraSelect .= ', impl_team.name AS implementation_team_name, rt.implementation_team_id AS tmpl_impl_team_id';
        }
        if (vri_has_column($db, 'vendor_risk_templates', 'current_control_measure')) {
            $extraSelect .= ', rt.current_control_measure AS tmpl_current_control_measure';
        }
        if (vri_has_column($db, 'vendor_risk_templates', 'additional_control_measure')) {
            $extraSelect .= ', rt.additional_control_measure AS tmpl_additional_control_measure';
        }
        if (vri_has_column($db, 'vendor_risk_templates', 'implementation_time')) {
            $extraSelect .= ', rt.implementation_time AS tmpl_implementation_time';
        }

        return [$extraSelect, $extraJoin];
    }

    /**
     * Merged display fields for UI: item overrides, else template; team/time from owner encoding or template columns.
     *
     * @param array<string,mixed> $row
     */
    function vrm_augment_risk_item_display_fields(array &$row): void
    {
        $ctrl = trim((string) ($row['control'] ?? ''));
        if ($ctrl === '') {
            $ctrl = trim((string) ($row['tmpl_current_control_measure'] ?? ''));
        }
        $mit = trim((string) ($row['mitigation'] ?? ''));
        if ($mit === '') {
            $mit = trim((string) ($row['tmpl_additional_control_measure'] ?? ''));
        }
        $ownerRaw = (string) ($row['owner'] ?? '');
        $impl = trim((string) ($row['implementation_team_name'] ?? ''));
        if ($impl === '') {
            if (preg_match('/^\s*Team:\s*(.+?)(?=\s*\|\s*ETA:|$)/us', $ownerRaw, $m)) {
                $impl = trim($m[1]);
            } elseif (preg_match('/\|\s*Team:\s*([^|]+?)(?=\s*\|\s*ETA:|$)/u', $ownerRaw, $m)) {
                $impl = trim($m[1]);
            }
        }
        $timeDisp = '';
        if (preg_match('/\s\|\s*ETA:\s*(.+)$/u', $ownerRaw, $mEta)) {
            $timeDisp = trim((string) $mEta[1]);
        }
        $tmplTime = trim((string) ($row['tmpl_implementation_time'] ?? ''));
        if ($timeDisp === '' && $tmplTime !== '') {
            $timeDisp = $tmplTime;
        }
        $tplTeamId = 0;
        if (array_key_exists('tmpl_impl_team_id', $row) && $row['tmpl_impl_team_id'] !== null && (string) $row['tmpl_impl_team_id'] !== '') {
            $tplTeamId = (int) $row['tmpl_impl_team_id'];
        }
        unset(
            $row['tmpl_current_control_measure'],
            $row['tmpl_additional_control_measure'],
            $row['implementation_team_name'],
            $row['tmpl_implementation_time'],
            $row['tmpl_impl_team_id']
        );
        $ownerPlain = trim($ownerRaw);
        if (preg_match('/^\s*Team:\s*/iu', $ownerPlain)) {
            $ownerPlain = '';
        } else {
            $ownerPlain = preg_replace('/\s\|\s*Team:.*$/u', '', $ownerPlain);
            $ownerPlain = preg_replace('/\s\|\s*ETA:.*$/u', '', $ownerPlain);
            $ownerPlain = trim($ownerPlain);
        }

        $row['current_measure_display'] = $ctrl;
        $row['additional_measure_display'] = $mit;
        if (trim((string) ($row['control'] ?? '')) === '') {
            $row['control'] = $ctrl;
        }
        if (trim((string) ($row['mitigation'] ?? '')) === '') {
            $row['mitigation'] = $mit;
        }
        $row['implementation_responsibility'] = $impl;
        $row['implementation_time_display'] = $timeDisp;
        $row['template_implementation_team_id'] = $tplTeamId;
        $row['owner_display_name'] = $ownerPlain;
    }

    /**
     * Resolve comma-separated coordinator team value ids into team names.
     *
     * @return string Display string like "Team A, Team B (phối hợp)".
     */
    function vrm_resolve_coordinator_responsibility(mysqli $db, array &$row): void
    {
        $raw = (string) ($row['coordinator_team_ids'] ?? '');
        $row['coordinator_responsibility'] = '';
        $ids = array_values(array_filter(array_map(
            static fn($v) => (int) $v,
            explode(',', $raw)
        ), static fn($v) => $v > 0));
        if ($ids === []) {
            return;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = mysqli_prepare($db, "SELECT name FROM team WHERE `value` IN ({$ph}) ORDER BY FIELD(`value`, {$ph})");
        if ($stmt === false) {
            return;
        }
        $types = str_repeat('i', count($ids) * 2);
        mysqli_stmt_bind_param($stmt, $types, ...array_merge($ids, $ids));
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $names = [];
        if ($res) {
            while ($r = mysqli_fetch_assoc($res)) {
                $n = trim((string) ($r['name'] ?? ''));
                if ($n !== '') {
                    $names[] = $n;
                }
            }
        }
        mysqli_stmt_close($stmt);
        $row['coordinator_responsibility'] = implode(', ', $names);
    }
