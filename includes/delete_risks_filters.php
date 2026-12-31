<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/org_scope.php'));

/**
 * Hierarchical Delete Risks filter.
 *
 * Legacy team_id[] URLs remain supported by the backend and by the hidden
 * fields rendered below. New selections use organizational parameters and are
 * resolved server-side into actual Team IDs.
 */
function render_delete_risk_filters_hierarchical($filters = [])
{
    global $lang, $escaper;

    $selected_teams = $filters['team_id'] ?? [];
    if (!is_array($selected_teams)) {
        $selected_teams = ($selected_teams === '' || $selected_teams === null) ? [] : [$selected_teams];
    }
    $selected_teams = array_values(array_unique(array_filter(array_map('intval', $selected_teams))));

    $selected_regulation = isset($filters['regulation']) ? (int)$filters['regulation'] : 0;
    $selected_risk_id = isset($filters['risk_id']) ? trim((string)$filters['risk_id']) : '';
    $org_active = !empty($filters['org_filter_active']);
    $org_validation = $filters['org_validation'] ?? ['valid' => true, 'errors' => []];

    $tree = org_scope_get_tree();
    $blocks = $tree['blocks'] ?? [];
    $unresolved = $tree['unresolved'] ?? null;

    $blocks_by_id = [];
    foreach ($blocks as $block) {
        $blocks_by_id[(int)$block['id']] = $block;
    }

    $selected_root = '';
    if ($org_active) {
        if (!empty($filters['org_unresolved'])) {
            $selected_root = 'unresolved';
        } elseif (!empty($filters['org_block_id'])) {
            $selected_root = (string)(int)$filters['org_block_id'];
        }
    }

    $selected_units = [];
    foreach (($filters['org_center_ids'] ?? []) as $center_id) {
        $selected_units[] = 'center:' . (int)$center_id;
    }
    foreach (($filters['org_direct_team_ids'] ?? []) as $team_id) {
        $selected_units[] = 'direct:' . (int)$team_id;
    }
    foreach (($filters['org_units'] ?? []) as $unit) {
        if (is_scalar($unit) && preg_match('/^(center|direct):\d+$/', (string)$unit)) {
            $selected_units[] = (string)$unit;
        }
    }
    $selected_units = array_values(array_unique($selected_units));

    $selected_departments = array_values(array_unique(array_filter(array_map(
        'intval',
        is_array($filters['org_department_ids'] ?? null) ? $filters['org_department_ids'] : []
    ))));

    $root_node = null;
    if ($selected_root === 'unresolved') {
        $root_node = $unresolved;
    } elseif ($selected_root !== '' && isset($blocks_by_id[(int)$selected_root])) {
        $root_node = $blocks_by_id[(int)$selected_root];
    }

    $root_risk_count = is_array($root_node) ? (int)($root_node['risk_count'] ?? 0) : 0;
    $all_division_checked = $org_active && !empty($filters['org_all_division']);

    $selected_center_ids = [];
    foreach ($selected_units as $unit) {
        if (str_starts_with($unit, 'center:')) {
            $selected_center_ids[] = (int)substr($unit, 7);
        }
    }

    $render_unit_options = static function ($node, array $selected, bool $unresolved_root = false) use ($escaper): string {
        if (!is_array($node)) {
            return '';
        }

        $html = '';
        $directTeams = $node['direct_teams'] ?? [];
        if (!empty($directTeams)) {
            $html .= "<optgroup label='" . $escaper->escapeHtml($unresolved_root ? 'Unassigned Teams' : 'Directly Attached Units') . "'>";
            foreach ($directTeams as $team) {
                $value = 'direct:' . (int)$team['value'];
                $isSelected = in_array($value, $selected, true) ? ' selected' : '';
                $html .= "<option value='" . $escaper->escapeHtml($value) . "'{$isSelected}>"
                    . $escaper->escapeHtml((string)$team['name'])
                    . " (" . (int)($team['risk_count'] ?? 0) . ")</option>";
            }
            $html .= '</optgroup>';
        }

        $centers = $node['centers'] ?? [];
        if (!empty($centers)) {
            $html .= "<optgroup label='Centers'>";
            foreach ($centers as $center) {
                $value = 'center:' . (int)$center['id'];
                $isSelected = in_array($value, $selected, true) ? ' selected' : '';
                $html .= "<option value='" . $escaper->escapeHtml($value) . "'{$isSelected}>"
                    . $escaper->escapeHtml((string)$center['name'])
                    . " (" . (int)($center['risk_count'] ?? 0) . ")</option>";
            }
            $html .= '</optgroup>';
        }

        return $html;
    };

    $render_department_options = static function ($node, array $selectedUnits, array $selectedDepartments) use ($escaper): string {
        if (!is_array($node)) {
            return '';
        }

        $selectedCenterIds = [];
        foreach ($selectedUnits as $unit) {
            if (str_starts_with($unit, 'center:')) {
                $selectedCenterIds[] = (int)substr($unit, 7);
            }
        }
        $selectedCenterLookup = array_fill_keys($selectedCenterIds, true);

        $html = '';
        foreach (($node['centers'] ?? []) as $center) {
            $centerId = (int)$center['id'];
            if (!isset($selectedCenterLookup[$centerId])) {
                continue;
            }
            $departments = $center['teams'] ?? [];
            if (empty($departments)) {
                continue;
            }
            $html .= "<optgroup label='" . $escaper->escapeHtml((string)$center['name']) . "'>";
            foreach ($departments as $team) {
                $teamId = (int)$team['value'];
                $isSelected = in_array($teamId, $selectedDepartments, true) ? ' selected' : '';
                $html .= "<option value='{$teamId}'{$isSelected}>"
                    . $escaper->escapeHtml((string)$team['name'])
                    . " (" . (int)($team['risk_count'] ?? 0) . ")</option>";
            }
            $html .= '</optgroup>';
        }

        return $html;
    };

    $initial_unit_options = $render_unit_options($root_node, $selected_units, $selected_root === 'unresolved');
    $initial_department_options = $render_department_options($root_node, $selected_units, $selected_departments);

    $json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $json_flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $org_tree_js = json_encode(
        ['blocks' => $blocks, 'unresolved' => $unresolved],
        $json_flags
    );
    $initial_org_js = json_encode([
        'root' => $selected_root,
        'allDivision' => $all_division_checked,
        'units' => $selected_units,
        'departments' => array_map('strval', $selected_departments),
    ], $json_flags);

    echo "<form method='get' action='' class='card-body my-2 border' id='delete_risks_filters'>";
    echo "<div class='row g-3 align-items-end'>";

    echo "<div class='col-md-2'>"
        . "<label for='filter_risk_id' class='form-label'>" . $escaper->escapeHtml($lang['ID'] ?? 'ID') . "</label>"
        . "<input type='text' id='filter_risk_id' name='risk_id' class='form-control' value='" . $escaper->escapeHtml($selected_risk_id) . "' placeholder='" . $escaper->escapeHtml($lang['RiskID'] ?? 'Risk Code / ID') . "'>"
        . "</div>";

    echo "<div class='col-md-3'>"
        . "<label for='filter_org_block_id' class='form-label'>" . $escaper->escapeHtml($lang['OrganizationScope'] ?? 'Organization Scope') . "</label>"
        . "<select id='filter_org_block_id' name='org_block_id' class='form-select'>"
        . "<option value=''>" . $escaper->escapeHtml($lang['All'] ?? 'All') . "</option>";

    foreach ($blocks as $block) {
        $isSelected = $selected_root === (string)(int)$block['id'] ? ' selected' : '';
        echo "<option value='" . (int)$block['id'] . "'{$isSelected}>"
            . $escaper->escapeHtml((string)$block['name'])
            . " (" . (int)($block['risk_count'] ?? 0) . ")</option>";
    }
    if ($unresolved !== null) {
        $isSelected = $selected_root === 'unresolved' ? ' selected' : '';
        echo "<option value='unresolved'{$isSelected}>"
            . $escaper->escapeHtml($lang['UnresolvedHierarchy'] ?? 'Unresolved / Other')
            . " (" . (int)($unresolved['risk_count'] ?? 0) . ")</option>";
    }

    echo "</select></div>";

    echo "<div class='col-md-3'>"
        . "<label for='filter_org_units' class='form-label'>" . $escaper->escapeHtml($lang['Center'] ?? 'Center') . " / " . $escaper->escapeHtml($lang['DirectUnits'] ?? 'Direct Units') . "</label>"
        . "<select id='filter_org_units' name='org_units[]' class='form-select multiselect' multiple='multiple' data-placeholder='" . $escaper->escapeHtml($lang['Select'] ?? 'Select') . "'>"
        . $initial_unit_options
        . "</select>"
        . "<div class='form-check mt-1'>"
        . "<input class='form-check-input' type='checkbox' id='filter_org_all_division' name='org_all_division' value='1'" . ($all_division_checked ? ' checked' : '') . ">"
        . "<label class='form-check-label small' for='filter_org_all_division'>"
        . $escaper->escapeHtml($lang['AllDivision'] ?? 'All Division')
        . " (<span id='org_all_division_count'>{$root_risk_count}</span>)</label>"
        . "</div>"
        . "</div>";

    echo "<div class='col-md-2'>"
        . "<label for='filter_org_department_ids' class='form-label'>" . $escaper->escapeHtml($lang['Department'] ?? 'Department') . "</label>"
        . "<div id='org_department_wrap' class='" . ($initial_department_options !== '' ? '' : 'd-none') . "'>"
        . "<select id='filter_org_department_ids' name='org_department_ids[]' class='form-select multiselect' multiple='multiple'>"
        . $initial_department_options
        . "</select>"
        . "</div>"
        . "<div id='org_department_empty' class='form-text " . ($initial_department_options !== '' ? 'd-none' : '') . "'>"
        . $escaper->escapeHtml($lang['NoDepartmentsForCenter'] ?? 'Select a Center with Departments.')
        . "</div>"
        . "</div>";

    echo "<div class='col-md-2'>"
        . "<label for='filter_regulation' class='form-label'>" . $escaper->escapeHtml($lang['ControlRegulation'] ?? 'Control Regulation') . "</label>"
        . "<select id='filter_regulation' name='regulation' class='form-select'>"
        . "<option value='0'>" . $escaper->escapeHtml($lang['AllRegulations'] ?? 'All Control Regulations') . "</option>";

    $db = db_open();
    try {
        $regulation_stmt = $db->prepare("
            SELECT DISTINCT f.value, f.name
            FROM risks r
            INNER JOIN frameworks f ON f.value = r.regulation
            WHERE r.regulation > 0
            ORDER BY f.name ASC
        ");
        $regulation_stmt->execute();
        $regulations = $regulation_stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } finally {
        db_close($db);
    }

    foreach ($regulations as $regulation) {
        $regulation_name = try_decrypt($regulation['name']);
        $isSelected = ((int)$regulation['value'] === $selected_regulation) ? ' selected' : '';
        echo "<option value='" . (int)$regulation['value'] . "'{$isSelected}>" . $escaper->escapeHtml($regulation_name) . "</option>";
    }

    echo "</select></div>";

    echo "<div class='col-md-12 d-flex flex-wrap gap-2 align-items-center mt-2'>"
        . "<button type='submit' class='btn btn-submit'>" . $escaper->escapeHtml($lang['Filter'] ?? 'Filter') . "</button>"
        . "<a href='delete_risks.php' class='btn btn-outline-secondary'>" . $escaper->escapeHtml($lang['Clear'] ?? 'Clear') . "</a>"
        . "<span class='text-muted small' id='org_scope_summary'></span>"
        . "</div>";

    echo "</div>";

    if ($org_active && empty($org_validation['valid'])) {
        $errors = $org_validation['errors'] ?? [];
        echo "<div class='alert alert-danger mt-2 mb-0'>"
            . $escaper->escapeHtml(implode(' ', $errors))
            . "</div>";
    }

    if (!$org_active && !empty($selected_teams)) {
        echo "<div class='alert alert-info mt-2 mb-0'>Legacy Team filter is active ("
            . count($selected_teams)
            . " Team(s)). It remains fully supported. Select an organizational scope above to switch to hierarchy filtering.";
        foreach ($selected_teams as $team_id) {
            echo "<input type='hidden' name='team_id[]' value='" . (int)$team_id . "'>";
        }
        echo "</div>";
    }

    echo "</form>";

    ?>
    <script type='text/javascript'>
    (function () {
        const orgTree = <?= $org_tree_js ?>;
        const initialOrg = <?= $initial_org_js ?>;
        let syncing = false;

        function escapeHtmlAttr(value) {
            return String(value === null || value === undefined ? '' : value)
                .replace(/&/g, '&amp;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
        }

        function findRoot(rootValue) {
            if (!rootValue) return null;
            if (rootValue === 'unresolved') return orgTree.unresolved || null;
            return (orgTree.blocks || []).find(function (b) { return String(b.id) === String(rootValue); }) || null;
        }

        function unitLabel(node, value) {
            if (!node) return value;
            const direct = (node.direct_teams || []).find(function (t) { return 'direct:' + t.value === value; });
            if (direct) return direct.name;
            const center = (node.centers || []).find(function (c) { return 'center:' + c.id === value; });
            return center ? center.name : value;
        }

        function buildUnitOptions(node, selected) {
            if (!node) return '';
            let html = '';
            const directTeams = node.direct_teams || [];
            if (directTeams.length) {
                html += "<optgroup label='" + (node.unit_type === 'UNRESOLVED' ? "Unassigned Teams" : "Directly Attached Units") + "'>";
                directTeams.forEach(function (team) {
                    const value = 'direct:' + team.value;
                    html += "<option value='" + value + "'" + (selected.indexOf(value) !== -1 ? " selected" : "") + ">"
                        + $('<div>').text(team.name).html() + " (" + (team.risk_count || 0) + ")</option>";
                });
                html += '</optgroup>';
            }
            const centers = node.centers || [];
            if (centers.length) {
                html += "<optgroup label='Centers'>";
                centers.forEach(function (center) {
                    const value = 'center:' + center.id;
                    html += "<option value='" + value + "'" + (selected.indexOf(value) !== -1 ? " selected" : "") + ">"
                        + $('<div>').text(center.name).html() + " (" + (center.risk_count || 0) + ")</option>";
                });
                html += '</optgroup>';
            }
            return html;
        }

        function buildDepartmentOptions(node, selectedUnits, selectedDepartments) {
            if (!node) return '';
            const selectedCenters = {};
            selectedUnits.forEach(function (unit) {
                if (unit.indexOf('center:') === 0) selectedCenters[unit.substring(7)] = true;
            });
            let html = '';
            (node.centers || []).forEach(function (center) {
                if (!selectedCenters[String(center.id)]) return;
                const teams = center.teams || [];
                if (!teams.length) return;
                html += "<optgroup label='" + escapeHtmlAttr(center.name) + "'>";
                teams.forEach(function (team) {
                    const value = String(team.value);
                    html += "<option value='" + value + "'" + (selectedDepartments.indexOf(value) !== -1 ? " selected" : "") + ">"
                        + $('<div>').text(team.name).html() + " (" + (team.risk_count || 0) + ")</option>";
                });
                html += '</optgroup>';
            });
            return html;
        }

        function destroyMultiselect($select) {
            if ($select.data('multiselect')) {
                $select.multiselect('destroy');
            }
        }

        function buildMultiselect($select, html, selected, onChange) {
            destroyMultiselect($select);
            $select.html(html);
            $select.off('change.orgscope');
            $select.multiselect({
                nonSelectedText: '—',
                allSelectedText: '—',
                includeSelectAllOption: true,
                enableClickableOptGroups: true,
                indentGroupOptions: true,
                enableCaseInsensitiveFiltering: true,
                buttonWidth: '100%'
            });
            if (selected && selected.length) {
                $select.multiselect('select', selected);
            }
            $select.on('change.orgscope', function () {
                if (!syncing && typeof onChange === 'function') onChange();
            });
        }

        function currentUnits() {
            return $('#filter_org_units').val() || [];
        }

        function currentDepartments() {
            return $('#filter_org_department_ids').val() || [];
        }

        function updateSummary() {
            const root = $('#filter_org_block_id').val();
            const rootNode = findRoot(root);
            const rootName = rootNode ? rootNode.name : 'All';
            const allDivision = $('#filter_org_all_division').is(':checked');
            const units = currentUnits();
            const departments = currentDepartments();
            let parts = [rootName];
            if (allDivision) {
                parts.push('All Division');
            } else if (units.length) {
                parts.push(units.map(function (u) { return unitLabel(rootNode, u); }).join(', '));
                if (departments.length) parts.push(departments.length + ' Department(s)');
            } else if (root) {
                parts.push('All Division (no lower-level filter)');
            }
            $('#org_scope_summary').text('Selected: ' + parts.join(' / '));
        }

        function syncDepartmentLevel() {
            const rootNode = findRoot($('#filter_org_block_id').val());
            const selectedUnits = currentUnits();
            const selectedDepartments = currentDepartments();
            const html = buildDepartmentOptions(rootNode, selectedUnits, selectedDepartments);
            if (!html) {
                $('#org_department_wrap').addClass('d-none');
                $('#org_department_empty').removeClass('d-none');
                destroyMultiselect($('#filter_org_department_ids'));
                $('#filter_org_department_ids').html('');
                $('#filter_org_department_ids').prop('disabled', false);
            } else {
                buildMultiselect($('#filter_org_department_ids'), html, selectedDepartments, function () {
                    updateSummary();
                });
                $('#org_department_wrap').removeClass('d-none');
                $('#org_department_empty').addClass('d-none');
            }
            updateSummary();
        }

        function syncAllDivisionState() {
            const checked = $('#filter_org_all_division').is(':checked');
            const rootNode = findRoot($('#filter_org_block_id').val());
            $('#org_all_division_count').text(rootNode ? (rootNode.risk_count || 0) : 0);

            if (checked) {
                syncing = true;
                if ($('#filter_org_units').data('multiselect')) $('#filter_org_units').multiselect('deselectAll', false);
                if ($('#filter_org_department_ids').data('multiselect')) $('#filter_org_department_ids').multiselect('deselectAll', false);
                $('#filter_org_units').prop('disabled', true);
                $('#filter_org_department_ids').prop('disabled', true);
                if ($('#filter_org_units').data('multiselect')) $('#filter_org_units').multiselect('disable');
                if ($('#filter_org_department_ids').data('multiselect')) $('#filter_org_department_ids').multiselect('disable');
                syncing = false;
                $('#org_department_wrap').addClass('d-none');
                $('#org_department_empty').addClass('d-none');
            } else {
                $('#filter_org_units').prop('disabled', false);
                $('#filter_org_department_ids').prop('disabled', false);
                if ($('#filter_org_units').data('multiselect')) $('#filter_org_units').multiselect('enable');
                if ($('#filter_org_department_ids').data('multiselect')) $('#filter_org_department_ids').multiselect('enable');
                syncDepartmentLevel();
            }
            updateSummary();
        }

        function rebuildForRoot() {
            const rootNode = findRoot($('#filter_org_block_id').val());
            const html = buildUnitOptions(rootNode, []);
            buildMultiselect($('#filter_org_units'), html, [], function () {
                $('#filter_org_all_division').prop('checked', false);
                syncDepartmentLevel();
            });
            $('#filter_org_all_division').prop('checked', false);
            $('#filter_org_all_division').prop('disabled', !rootNode);
            syncAllDivisionState();
        }

        $(function () {
            // Initial server-rendered options are rebuilt through the same path
            // so URL round-tripping and display stay consistent.
            const rootNode = findRoot(initialOrg.root);
            const initialUnitsHtml = buildUnitOptions(rootNode, initialOrg.units);
            buildMultiselect($('#filter_org_units'), initialUnitsHtml, initialOrg.units, function () {
                $('#filter_org_all_division').prop('checked', false);
                syncDepartmentLevel();
            });

            const initialDepartmentsHtml = buildDepartmentOptions(rootNode, initialOrg.units, initialOrg.departments);
            if (initialDepartmentsHtml) {
                buildMultiselect($('#filter_org_department_ids'), initialDepartmentsHtml, initialOrg.departments, function () {
                    updateSummary();
                });
                $('#org_department_wrap').removeClass('d-none');
                $('#org_department_empty').addClass('d-none');
            } else {
                $('#filter_org_department_ids').html('');
                destroyMultiselect($('#filter_org_department_ids'));
                $('#org_department_wrap').addClass('d-none');
                $('#org_department_empty').removeClass('d-none');
            }

            $('#filter_org_all_division').prop('checked', !!initialOrg.allDivision);
            $('#filter_org_all_division').prop('disabled', !rootNode);
            if (initialOrg.allDivision) {
                $('#filter_org_units').prop('disabled', true);
                $('#filter_org_department_ids').prop('disabled', true);
                if ($('#filter_org_units').data('multiselect')) $('#filter_org_units').multiselect('disable');
                if ($('#filter_org_department_ids').data('multiselect')) $('#filter_org_department_ids').multiselect('disable');
                $('#org_department_wrap').addClass('d-none');
            }

            $('#filter_org_block_id').on('change', function () {
                rebuildForRoot();
            });
            $('#filter_org_all_division').on('change', function () {
                syncAllDivisionState();
            });

            updateSummary();
        });
    })();
    </script>
    <?php
}
