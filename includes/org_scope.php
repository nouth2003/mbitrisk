<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Read-only organizational scope resolver.
 *
 * Model:
 *   BLOCK (centers.unit_type = 'BLOCK')
 *     -> CENTER (centers.parent_center_id = block.id, unit_type = 'CENTER')
 *     -> DEPARTMENT / TEAM (team.center_id = center.id)
 *
 * A team whose center_id points directly to a BLOCK is a directly attached
 * unit of that division. Teams with no valid Center are exposed as unresolved.
 *
 * This file never writes to the database and never changes Team ownership,
 * Risk ownership, membership, Center assignments, or RBAC records.
 */

if (!function_exists('org_scope_hierarchy_available')) {
    /**
     * Whether migration 135 hierarchy metadata is present.
     */
    function org_scope_hierarchy_available(): bool
    {
        if (!function_exists('field_exists_in_table')) {
            return false;
        }

        return field_exists_in_table('unit_type', 'centers')
            && field_exists_in_table('parent_center_id', 'centers');
    }
}

if (!function_exists('org_scope_normalize_int_ids')) {
    /**
     * @param mixed $value
     * @return int[]
     */
    function org_scope_normalize_int_ids($value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (!is_array($value)) {
            $value = [$value];
        }

        $ids = [];
        foreach ($value as $item) {
            if (is_array($item) || is_object($item)) {
                continue;
            }
            $id = filter_var($item, FILTER_VALIDATE_INT);
            if ($id !== false && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }
}

if (!function_exists('org_scope_get_blocks')) {
    /**
     * @return array<int, array<string, mixed>>
     */
    function org_scope_get_blocks(): array
    {
        if (!org_scope_hierarchy_available()) {
            return [];
        }

        $db = db_open();
        try {
            $stmt = $db->query("
                SELECT id, name, prefix
                FROM centers
                WHERE unit_type = 'BLOCK'
                ORDER BY name ASC, id ASC
            ");
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('org_scope_get_centers')) {
    /**
     * @return array<int, array<string, mixed>>
     */
    function org_scope_get_centers(?int $blockId = null): array
    {
        if (!org_scope_hierarchy_available()) {
            return [];
        }

        $db = db_open();
        try {
            if ($blockId !== null && $blockId > 0) {
                $stmt = $db->prepare("
                    SELECT id, name, prefix, unit_type, parent_center_id
                    FROM centers
                    WHERE unit_type = 'CENTER' AND parent_center_id = :block_id
                    ORDER BY name ASC, id ASC
                ");
                $stmt->execute([':block_id' => $blockId]);
            } else {
                $stmt = $db->query("
                    SELECT id, name, prefix, unit_type, parent_center_id
                    FROM centers
                    WHERE unit_type = 'CENTER'
                    ORDER BY name ASC, id ASC
                ");
            }
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('org_scope_team_ids_for_block')) {
    /**
     * All teams owned by a Division: directly attached teams plus teams of all
     * child Centers.
     *
     * @return int[]
     */
    function org_scope_team_ids_for_block(int $blockId): array
    {
        if ($blockId <= 0 || !org_scope_hierarchy_available()) {
            return [];
        }

        $db = db_open();
        try {
            $stmt = $db->prepare("
                SELECT DISTINCT t.value
                FROM team t
                LEFT JOIN centers c ON c.id = t.center_id
                WHERE t.center_id = :block_id
                   OR c.parent_center_id = :block_id
                ORDER BY t.value ASC
            ");
            $stmt->execute([':block_id' => $blockId]);
            return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('org_scope_team_ids_for_block_direct')) {
    /**
     * Only the teams directly attached to a Division, not child Centers.
     *
     * @return int[]
     */
    function org_scope_team_ids_for_block_direct(int $blockId): array
    {
        if ($blockId <= 0 || !org_scope_hierarchy_available()) {
            return [];
        }

        $db = db_open();
        try {
            $stmt = $db->prepare("
                SELECT value
                FROM team
                WHERE center_id = :block_id
                ORDER BY value ASC
            ");
            $stmt->execute([':block_id' => $blockId]);
            return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('org_scope_team_ids_for_center')) {
    /**
     * All teams whose center_id is the selected Center.
     *
     * @return int[]
     */
    function org_scope_team_ids_for_center(int $centerId): array
    {
        if ($centerId <= 0 || !org_scope_hierarchy_available()) {
            return [];
        }

        $db = db_open();
        try {
            $stmt = $db->prepare("
                SELECT value
                FROM team
                WHERE center_id = :center_id
                ORDER BY value ASC
            ");
            $stmt->execute([':center_id' => $centerId]);
            return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('org_scope_team_ids_for_unresolved')) {
    /**
     * Teams attached to unresolved Centers, orphan Centers, or no Center.
     *
     * @return int[]
     */
    function org_scope_team_ids_for_unresolved(): array
    {
        if (!org_scope_hierarchy_available()) {
            return [];
        }

        $db = db_open();
        try {
            $stmt = $db->query("
                SELECT DISTINCT t.value
                FROM team t
                LEFT JOIN centers c ON c.id = t.center_id
                LEFT JOIN centers parent ON parent.id = c.parent_center_id
                WHERE t.center_id IS NULL
                   OR t.center_id = 0
                   OR c.id IS NULL
                   OR (
                        c.unit_type = 'CENTER'
                        AND (c.parent_center_id IS NULL OR parent.id IS NULL OR parent.unit_type <> 'BLOCK')
                   )
                ORDER BY t.value ASC
            ");
            return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('org_scope_get_tree')) {
    /**
     * Full organization tree with empty units and Risk counts.
     *
     * @return array{blocks: array<int, array<string, mixed>>, unresolved: ?array<string, mixed>}
     */
    function org_scope_get_tree(): array
    {
        if (!org_scope_hierarchy_available()) {
            return ['blocks' => [], 'unresolved' => null];
        }

        $db = db_open();
        try {
            $centers = $db->query("
                SELECT id, name, prefix, unit_type, parent_center_id
                FROM centers
                ORDER BY name ASC, id ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $teams = $db->query("
                SELECT
                    t.value,
                    t.name,
                    t.center_id,
                    COUNT(r.id) AS risk_count
                FROM team t
                LEFT JOIN risks r ON r.team_id = t.value
                GROUP BY t.value, t.name, t.center_id
                ORDER BY t.name ASC, t.value ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } finally {
            db_close($db);
        }

        $centersById = [];
        foreach ($centers as $center) {
            $center['teams'] = [];
            $center['risk_count'] = 0;
            $centersById[(int) $center['id']] = $center;
        }

        $teamsByCenter = [];
        $orphanTeams = [];
        foreach ($teams as $team) {
            $team['value'] = (int) $team['value'];
            $team['center_id'] = (int) ($team['center_id'] ?? 0);
            $team['risk_count'] = (int) ($team['risk_count'] ?? 0);

            if ($team['center_id'] > 0 && isset($centersById[$team['center_id']])) {
                $teamsByCenter[$team['center_id']][] = $team;
            } else {
                $orphanTeams[] = $team;
            }
        }

        foreach ($centersById as $centerId => &$center) {
            $centerTeams = $teamsByCenter[$centerId] ?? [];
            $center['teams'] = $centerTeams;
            $center['risk_count'] = array_sum(array_column($centerTeams, 'risk_count'));
        }
        unset($center);

        $blocks = [];
        foreach ($centersById as $center) {
            if (($center['unit_type'] ?? 'CENTER') !== 'BLOCK') {
                continue;
            }

            $blockId = (int) $center['id'];
            $directTeams = $teamsByCenter[$blockId] ?? [];
            $childCenters = [];
            $blockRiskCount = array_sum(array_column($directTeams, 'risk_count'));

            foreach ($centersById as $possibleChild) {
                if ((int) ($possibleChild['parent_center_id'] ?? 0) !== $blockId) {
                    continue;
                }
                $childCenters[] = $possibleChild;
                $blockRiskCount += (int) $possibleChild['risk_count'];
            }

            $blocks[] = [
                'id' => $blockId,
                'name' => (string) $center['name'],
                'prefix' => (string) ($center['prefix'] ?? ''),
                'unit_type' => 'BLOCK',
                'direct_teams' => $directTeams,
                'centers' => $childCenters,
                'risk_count' => $blockRiskCount,
            ];
        }

        $unresolvedCenters = [];
        foreach ($centersById as $center) {
            if (($center['unit_type'] ?? 'CENTER') === 'BLOCK') {
                continue;
            }
            $parentId = (int) ($center['parent_center_id'] ?? 0);
            $parent = $parentId > 0 ? ($centersById[$parentId] ?? null) : null;
            if ($parent === null || ($parent['unit_type'] ?? '') !== 'BLOCK') {
                $unresolvedCenters[] = $center;
            }
        }

        $unresolved = null;
        if (!empty($unresolvedCenters) || !empty($orphanTeams)) {
            $unresolvedRiskCount = array_sum(array_column($orphanTeams, 'risk_count'));
            foreach ($unresolvedCenters as $unresolvedCenter) {
                $unresolvedRiskCount += (int) $unresolvedCenter['risk_count'];
            }

            $unresolved = [
                'id' => 0,
                'name' => 'Unresolved / Other',
                'prefix' => '',
                'unit_type' => 'UNRESOLVED',
                'direct_teams' => $orphanTeams,
                'centers' => $unresolvedCenters,
                'risk_count' => $unresolvedRiskCount,
            ];
        }

        usort($blocks, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        if ($unresolved !== null) {
            usort($unresolved['centers'], static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        }

        return ['blocks' => $blocks, 'unresolved' => $unresolved];
    }
}

if (!function_exists('org_scope_parse_token')) {
    /**
     * @return array{type: string, id: int}|null
     */
    function org_scope_parse_token(string $token): ?array
    {
        if (!preg_match('/^([a-z\-]+):(\d+)$/', trim($token), $matches)) {
            return null;
        }

        return ['type' => $matches[1], 'id' => (int) $matches[2]];
    }
}

if (!function_exists('org_scope_center_context')) {
    /**
     * @return array{id:int,unit_type:string,parent_center_id:int,parent_unit_type:?string}|null
     */
    function org_scope_center_context(int $centerId): ?array
    {
        if ($centerId <= 0 || !org_scope_hierarchy_available()) {
            return null;
        }

        $db = db_open();
        try {
            $stmt = $db->prepare("
                SELECT c.id, c.unit_type, c.parent_center_id, p.unit_type AS parent_unit_type
                FROM centers c
                LEFT JOIN centers p ON p.id = c.parent_center_id
                WHERE c.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $centerId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } finally {
            db_close($db);
        }

        if (!$row) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'unit_type' => (string) ($row['unit_type'] ?? ''),
            'parent_center_id' => (int) ($row['parent_center_id'] ?? 0),
            'parent_unit_type' => $row['parent_unit_type'] ?? null,
        ];
    }
}

if (!function_exists('org_scope_team_context')) {
    /**
     * @return array{value:int,center_id:int,center_unit_type:?string,parent_center_id:int}|null
     */
    function org_scope_team_context(int $teamId): ?array
    {
        if ($teamId <= 0) {
            return null;
        }

        $db = db_open();
        try {
            $stmt = $db->prepare("
                SELECT t.value, t.center_id, c.unit_type AS center_unit_type, c.parent_center_id
                FROM team t
                LEFT JOIN centers c ON c.id = t.center_id
                WHERE t.value = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $teamId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } finally {
            db_close($db);
        }

        if (!$row) {
            return null;
        }

        return [
            'value' => (int) $row['value'],
            'center_id' => (int) ($row['center_id'] ?? 0),
            'center_unit_type' => $row['center_unit_type'] ?? null,
            'parent_center_id' => (int) ($row['parent_center_id'] ?? 0),
        ];
    }
}

if (!function_exists('org_scope_validate_selection')) {
    /**
     * Validate selection tokens and resolve them to Team IDs.
     *
     * Supported tokens:
     *   block:<id>         entire Division (direct Teams + child Centers)
     *   direct-block:<id>  only Teams directly attached to a Division
     *   center:<id>        all Teams of a Center
     *   direct:<id>        one directly attached Team under a BLOCK
     *   team:<id>          one Department / Team
     *   unresolved:0       all Teams in unresolved / unassigned units
     *
     * @param array<int, string> $selection
     * @return array{valid: bool, errors: array<int, string>, team_ids: array<int, int>, tokens: array<int, string>}
     */
    function org_scope_validate_selection(array $selection, ?int $contextBlockId = null, bool $contextUnresolved = false): array
    {
        $result = ['valid' => true, 'errors' => [], 'team_ids' => [], 'tokens' => []];

        if (!org_scope_hierarchy_available()) {
            $result['valid'] = false;
            $result['errors'][] = 'Organizational hierarchy metadata is not available.';
            return $result;
        }

        $contextBlockId = $contextBlockId !== null ? (int) $contextBlockId : null;
        if ($contextBlockId !== null && $contextBlockId > 0) {
            $blockContext = org_scope_center_context($contextBlockId);
            if ($blockContext === null || $blockContext['unit_type'] !== 'BLOCK') {
                $result['valid'] = false;
                $result['errors'][] = 'Selected Division is not a valid BLOCK.';
                return $result;
            }
        }

        $seenTokens = [];
        $teamIds = [];
        $centerTeamSets = [];
        $selectedCenterIds = [];
        $selectedDepartmentTeamIds = [];

        foreach ($selection as $token) {
            if (!is_scalar($token)) {
                $result['valid'] = false;
                $result['errors'][] = 'Invalid organizational selection token.';
                continue;
            }

            $token = trim((string) $token);
            if ($token === '') {
                continue;
            }
            if (isset($seenTokens[$token])) {
                continue;
            }
            $seenTokens[$token] = true;

            $parsed = org_scope_parse_token($token);
            if ($parsed === null) {
                $result['valid'] = false;
                $result['errors'][] = 'Invalid organizational selection: ' . $token;
                continue;
            }

            $type = $parsed['type'];
            $id = (int) $parsed['id'];

            if ($type === 'unresolved') {
                $teamIds = array_merge($teamIds, org_scope_team_ids_for_unresolved());
                $result['tokens'][] = $token;
                continue;
            }

            if ($id <= 0) {
                $result['valid'] = false;
                $result['errors'][] = 'Invalid organizational unit ID.';
                continue;
            }

            if ($type === 'block' || $type === 'direct-block') {
                $db = db_open();
                try {
                    $stmt = $db->prepare("SELECT unit_type FROM centers WHERE id = :id LIMIT 1");
                    $stmt->execute([':id' => $id]);
                    $unitType = (string) $stmt->fetchColumn();
                } finally {
                    db_close($db);
                }

                if ($unitType !== 'BLOCK') {
                    $result['valid'] = false;
                    $result['errors'][] = "Center {$id} is not a Division/BLOCK.";
                    continue;
                }

                $teamIds = array_merge(
                    $teamIds,
                    $type === 'block' ? org_scope_team_ids_for_block($id) : org_scope_team_ids_for_block_direct($id)
                );
                $result['tokens'][] = $token;
                continue;
            }

            if ($type === 'center') {
                $centerContext = org_scope_center_context($id);
                if ($centerContext === null || $centerContext['unit_type'] !== 'CENTER') {
                    $result['valid'] = false;
                    $result['errors'][] = "Center {$id} is not a Center.";
                    continue;
                }

                if ($centerContext['parent_unit_type'] !== null && $centerContext['parent_unit_type'] !== 'BLOCK') {
                    $result['valid'] = false;
                    $result['errors'][] = "Center {$id} has an invalid parent type.";
                    continue;
                }

                if ($contextBlockId !== null && $contextBlockId > 0) {
                    if ($centerContext['parent_center_id'] !== $contextBlockId
                        || $centerContext['parent_unit_type'] !== 'BLOCK') {
                        $result['valid'] = false;
                        $result['errors'][] = "Center {$id} does not belong to the selected Division.";
                        continue;
                    }
                } elseif ($contextUnresolved) {
                    if ($centerContext['parent_center_id'] !== 0) {
                        $result['valid'] = false;
                        $result['errors'][] = "Center {$id} belongs to a Division and is not an unresolved unit.";
                        continue;
                    }
                }

                $resolvedCenterTeams = org_scope_team_ids_for_center($id);
                $centerTeamSets[$id] = $resolvedCenterTeams;
                $selectedCenterIds[] = $id;
                $teamIds = array_merge($teamIds, $resolvedCenterTeams);
                $result['tokens'][] = $token;
                continue;
            }

            if ($type === 'team' || $type === 'direct') {
                $teamContext = org_scope_team_context($id);
                if ($teamContext === null) {
                    $result['valid'] = false;
                    $result['errors'][] = $type === 'direct'
                        ? "Team {$id} is not a direct unit of a Division."
                        : "Team {$id} does not exist.";
                    continue;
                }

                if ($type === 'direct') {
                    if ($teamContext['center_unit_type'] !== 'BLOCK') {
                        $result['valid'] = false;
                        $result['errors'][] = "Team {$id} is not a direct unit of a Division.";
                        continue;
                    }
                    if ($contextBlockId !== null && $contextBlockId > 0 && $teamContext['center_id'] !== $contextBlockId) {
                        $result['valid'] = false;
                        $result['errors'][] = "Team {$id} is not a direct unit of the selected Division.";
                        continue;
                    }
                    if ($contextUnresolved) {
                        $result['valid'] = false;
                        $result['errors'][] = "Team {$id} is not an unresolved unit.";
                        continue;
                    }
                } else {
                    if ($contextBlockId !== null && $contextBlockId > 0) {
                        if ($teamContext['center_id'] !== $contextBlockId
                            && $teamContext['parent_center_id'] !== $contextBlockId) {
                            $result['valid'] = false;
                            $result['errors'][] = "Team {$id} does not belong to the selected Division.";
                            continue;
                        }
                    } elseif ($contextUnresolved) {
                        if ($teamContext['center_id'] !== 0 && $teamContext['parent_center_id'] !== 0) {
                            $result['valid'] = false;
                            $result['errors'][] = "Team {$id} belongs to a Division and is not an unresolved unit.";
                            continue;
                        }
                    }
                }

                $teamIds[] = $id;
                if ($type === 'team') {
                    $selectedDepartmentTeamIds[] = $id;
                }
                $result['tokens'][] = $token;
                continue;
            }

            $result['valid'] = false;
            $result['errors'][] = 'Unknown organizational selection type: ' . $type;
        }

        // Any explicitly selected Department must belong to one of the selected
        // Centers when Center selection is present. This prevents a Department
        // from another Center/Division being unioned into the result.
        if (!empty($selectedDepartmentTeamIds) && !empty($selectedCenterIds)) {
            $selectedCenterLookup = array_fill_keys($selectedCenterIds, true);
            foreach ($selectedDepartmentTeamIds as $teamId) {
                $teamContext = org_scope_team_context($teamId);
                if ($teamContext === null || !isset($selectedCenterLookup[$teamContext['center_id']])) {
                    $result['valid'] = false;
                    $result['errors'][] = "Team {$teamId} does not belong to a selected Center.";
                }
            }
        }

        // Refinement rule: if a Center and one or more of its Departments are
        // both selected, the explicitly selected Departments narrow that Center
        // instead of being unioned with "all Teams in the Center".
        if (!empty($centerTeamSets) && !empty($selectedDepartmentTeamIds)) {
            $selectedDepartmentTeamIds = array_values(array_unique(array_map('intval', $selectedDepartmentTeamIds)));
            $db = db_open();
            try {
                $placeholders = implode(',', array_fill(0, count($selectedDepartmentTeamIds), '?'));
                $stmt = $db->prepare("SELECT value, center_id FROM team WHERE value IN ({$placeholders})");
                $stmt->execute($selectedDepartmentTeamIds);
                $selectedByCenter = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    $centerId = (int) ($row['center_id'] ?? 0);
                    if ($centerId > 0) {
                        $selectedByCenter[$centerId][] = (int) $row['value'];
                    }
                }
            } finally {
                db_close($db);
            }

            foreach ($centerTeamSets as $centerId => $centerTeams) {
                if (empty($selectedByCenter[$centerId])) {
                    continue;
                }
                $teamIds = array_values(array_diff($teamIds, $centerTeams));
                $teamIds = array_merge($teamIds, $selectedByCenter[$centerId]);
            }
        }

        if (!$result['valid']) {
            // Fail closed: callers must never consume a partial Team set from
            // an invalid organizational selection.
            $result['team_ids'] = [];
        } else {
            $result['team_ids'] = array_values(array_unique(array_filter(array_map('intval', $teamIds))));
        }
        $result['tokens'] = array_values(array_unique($result['tokens']));

        return $result;
    }
}

if (!function_exists('org_scope_resolve_team_ids')) {
    /**
     * Resolve selection tokens to actual Team IDs. Invalid selections return [].
     *
     * @param array<int, string> $selection
     * @return int[]
     */
    function org_scope_resolve_team_ids(array $selection, ?int $contextBlockId = null, bool $contextUnresolved = false): array
    {
        $validation = org_scope_validate_selection($selection, $contextBlockId, $contextUnresolved);
        return $validation['valid'] ? $validation['team_ids'] : [];
    }
}

if (!function_exists('org_scope_selection_from_request')) {
    /**
     * Build validated selection tokens from request parameters.
     *
     * @param array<string, mixed> $request
     * @return array{tokens: array<int, string>, all_division: bool, block_id: int, center_ids: array<int, int>, direct_team_ids: array<int, int>, department_ids: array<int, int>, unresolved: bool, present: bool}
     */
    function org_scope_selection_from_request(array $request): array
    {
        $rawBlock = $request['org_block_id'] ?? '';
        $unresolved = !empty($request['org_unresolved']) || (string) $rawBlock === 'unresolved';
        $blockId = $unresolved ? 0 : (int) $rawBlock;
        $allDivision = !empty($request['org_all_division']);
        $directBlock = !empty($request['org_direct_block']);
        $centerIds = org_scope_normalize_int_ids($request['org_center_ids'] ?? []);
        $directTeamIds = org_scope_normalize_int_ids($request['org_direct_team_ids'] ?? []);
        $departmentIds = org_scope_normalize_int_ids($request['org_department_ids'] ?? []);

        // New UI submits mixed unit tokens: center:<id> or direct:<teamId>.
        $units = $request['org_units'] ?? [];
        if (!is_array($units)) {
            $units = $units === '' ? [] : [$units];
        }
        $invalidTokens = [];
        foreach ($units as $unit) {
            if (!is_scalar($unit)) {
                continue;
            }
            $unitToken = trim((string) $unit);
            if ($unitToken === '') {
                continue;
            }
            $parsedUnit = org_scope_parse_token($unitToken);
            if ($parsedUnit === null) {
                $invalidTokens[] = $unitToken;
                continue;
            }
            if ($parsedUnit['type'] === 'center') {
                $centerIds[] = $parsedUnit['id'];
            } elseif ($parsedUnit['type'] === 'direct') {
                $directTeamIds[] = $parsedUnit['id'];
            } else {
                // Syntactically valid but unsupported unit namespace. Treat it
                // as invalid instead of silently dropping it, so a mixed
                // selection cannot degrade into a partial valid result.
                $invalidTokens[] = $unitToken;
            }
        }
        $centerIds = array_values(array_unique(array_filter($centerIds)));
        $directTeamIds = array_values(array_unique(array_filter($directTeamIds)));

        $present = (string) $rawBlock !== ''
            || $allDivision
            || $directBlock
            || $unresolved
            || !empty($centerIds)
            || !empty($directTeamIds)
            || !empty($departmentIds)
            || !empty($units);

        $tokens = [];
        if ($unresolved) {
            $tokens[] = 'unresolved:0';
        } elseif ($blockId > 0 && $allDivision) {
            $tokens[] = 'block:' . $blockId;
        } elseif ($blockId > 0 && $directBlock) {
            $tokens[] = 'direct-block:' . $blockId;
        } elseif ($blockId > 0 && empty($centerIds) && empty($directTeamIds) && empty($departmentIds)) {
            // Selecting a Division with no lower-level restriction means the whole Division.
            $tokens[] = 'block:' . $blockId;
        } else {
            foreach ($centerIds as $centerId) {
                $tokens[] = 'center:' . $centerId;
            }
            foreach ($directTeamIds as $teamId) {
                $tokens[] = 'direct:' . $teamId;
            }
            foreach ($departmentIds as $teamId) {
                $tokens[] = 'team:' . $teamId;
            }
        }

        foreach ($invalidTokens as $invalidToken) {
            $tokens[] = $invalidToken;
        }

        $incompleteHierarchy = $present
            && !$unresolved
            && $blockId <= 0
            && ($allDivision || $directBlock || !empty($centerIds) || !empty($directTeamIds) || !empty($departmentIds));

        return [
            'tokens' => array_values(array_unique($tokens)),
            'all_division' => $allDivision,
            'block_id' => $blockId,
            'center_ids' => $centerIds,
            'direct_team_ids' => $directTeamIds,
            'department_ids' => $departmentIds,
            'unresolved' => $unresolved,
            'present' => $present,
            'incomplete_hierarchy' => $incompleteHierarchy,
        ];
    }
}

if (!function_exists('org_scope_center_has_children')) {
    function org_scope_center_has_children(int $centerId): bool
    {
        if ($centerId <= 0 || !org_scope_hierarchy_available()) {
            return false;
        }

        $db = db_open();
        try {
            $stmt = $db->prepare("SELECT 1 FROM centers WHERE parent_center_id = :id LIMIT 1");
            $stmt->execute([':id' => $centerId]);
            return (bool) $stmt->fetchColumn();
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('org_scope_validate_center_parent')) {
    /**
     * Validate a Center admin change.
     *
     * @return array{valid: bool, error: string}
     */
    function org_scope_validate_center_parent(int $centerId, int $parentId, string $unitType): array
    {
        $unitType = strtoupper(trim($unitType));
        if (!in_array($unitType, ['BLOCK', 'CENTER'], true)) {
            return ['valid' => false, 'error' => 'Unit type must be BLOCK or CENTER.'];
        }

        if (!org_scope_hierarchy_available()) {
            return ['valid' => false, 'error' => 'Organizational hierarchy schema is not available.'];
        }

        if ($unitType === 'BLOCK') {
            if ($parentId > 0) {
                return ['valid' => false, 'error' => 'A Division/BLOCK cannot have a parent.'];
            }
            return ['valid' => true, 'error' => ''];
        }

        // Changing a Center that already has child Centers into a CENTER would create depth > 2.
        if ($centerId > 0 && org_scope_center_has_children($centerId)) {
            return ['valid' => false, 'error' => 'This unit has child Centers. It must remain a Division/BLOCK.'];
        }

        if ($parentId <= 0) {
            return ['valid' => true, 'error' => ''];
        }

        if ($parentId === $centerId) {
            return ['valid' => false, 'error' => 'A Center cannot be its own parent.'];
        }

        $db = db_open();
        try {
            $stmt = $db->prepare("SELECT unit_type, parent_center_id FROM centers WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $parentId]);
            $parent = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$parent) {
                return ['valid' => false, 'error' => 'Selected parent Division does not exist.'];
            }
            if (($parent['unit_type'] ?? '') !== 'BLOCK') {
                return ['valid' => false, 'error' => 'A Center parent must be a Division/BLOCK.'];
            }

            // Defensive cycle check for data that may have been edited manually.
            $ancestorId = $parentId;
            $visited = [];
            while ($ancestorId > 0 && !isset($visited[$ancestorId])) {
                if ($ancestorId === $centerId) {
                    return ['valid' => false, 'error' => 'Circular hierarchy is not allowed.'];
                }
                $visited[$ancestorId] = true;
                $stmt = $db->prepare("SELECT parent_center_id FROM centers WHERE id = :id LIMIT 1");
                $stmt->execute([':id' => $ancestorId]);
                $ancestorId = (int) ($stmt->fetchColumn() ?: 0);
            }
        } finally {
            db_close($db);
        }

        return ['valid' => true, 'error' => ''];
    }
}
