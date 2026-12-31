<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/vrm_risk_score.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_template_categories.php'));

    $ctx = vrm_api_json_bootstrap('view');
    $db = $ctx['db'];
    $action = $ctx['action'];
    $user_id = (int)$ctx['user_id'];

    vrm_ensure_vendor_risk_templates_schema();

    $mutating = in_array($action, ['create', 'update', 'delete'], true);
    if ($mutating) {
        vrm_verify_csrf();
        vrm_require_vendor_catalog_edit($user_id);
    } else {
        vrm_api_require_vrm_module_access($user_id);
    }

    /**
     * Detect optional columns for backward-compatible save.
     * @param mysqli $db
     * @param string $column
     */
    function vrt_has_column(mysqli $db, string $column): bool
    {
        static $cache = [];
        if (array_key_exists($column, $cache)) {
            return (bool) $cache[$column];
        }
        $safe = mysqli_real_escape_string($db, $column);
        $q = "SHOW COLUMNS FROM vendor_risk_templates LIKE '{$safe}'";
        $res = mysqli_query($db, $q);
        $cache[$column] = ($res && mysqli_num_rows($res) > 0);

        return (bool) $cache[$column];
    }

    switch ($action) {
        case 'list':
            $templates = [];
            $query = "SELECT * FROM vendor_risk_templates WHERE is_active = 1 ORDER BY category, title";
            $result = mysqli_query($db, $query);
            if ($result === false) {
                echo json_encode(['success' => false, 'message' => 'Failed to load templates', 'data' => []]);
                break;
            }
            while ($row = mysqli_fetch_assoc($result)) {
                $impactLevel = vrm_vendor_risk_enum_to_level($row['default_impact'] ?? null);
                $likelihoodLevel = vrm_vendor_risk_enum_to_level($row['default_likelihood'] ?? null);
                $raw = ($impactLevel > 0 && $likelihoodLevel > 0) ? ($impactLevel * $likelihoodLevel) : 0.0;
                $norm = normalize_risk_score($raw);

                // In this system vendor templates only store default impact/likelihood,
                // so inherent/residual numeric scores are computed from the same inputs.
                $row['inherent_impact'] = $row['default_impact'] ?? null;
                $row['inherent_likelihood'] = $row['default_likelihood'] ?? null;
                $row['inherent_risk'] = $norm;

                $resImpact = $row['residual_impact'] ?? ($row['default_impact'] ?? null);
                $resLikelihood = $row['residual_likelihood'] ?? ($row['default_likelihood'] ?? null);
                if ($resImpact === '' || $resImpact === null) {
                    $resImpact = $row['default_impact'] ?? null;
                }
                if ($resLikelihood === '' || $resLikelihood === null) {
                    $resLikelihood = $row['default_likelihood'] ?? null;
                }
                $resI = vrm_vendor_risk_enum_to_level($resImpact);
                $resL = vrm_vendor_risk_enum_to_level($resLikelihood);
                $resRaw = ($resI > 0 && $resL > 0) ? ($resI * $resL) : 0.0;

                $row['residual_impact'] = $resImpact;
                $row['residual_likelihood'] = $resLikelihood;
                $row['residual_risk'] = normalize_risk_score($resRaw);

                $templates[] = $row;
            }

            echo json_encode(['success' => true, 'data' => $templates]);
            break;

        case 'get':
            $templateId = (int)$_POST['id'];
            $query = "SELECT * FROM vendor_risk_templates WHERE id = ?";
            $stmt = mysqli_prepare($db, $query);
            mysqli_stmt_bind_param($stmt, "i", $templateId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);

            if ($template = mysqli_fetch_assoc($result)) {
                echo json_encode(['success' => true, 'template' => $template]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Template not found']);
            }
            break;

        case 'teams':
            $teams_by_center = [];
            $res = mysqli_query($db, "
                SELECT t.value, t.name, t.center_id, c.name AS center_name, c.prefix AS center_prefix
                FROM team t
                LEFT JOIN centers c ON t.center_id = c.id
                ORDER BY c.name, t.name
            ");
            if ($res) {
                $grouped = [];
                while ($row = mysqli_fetch_assoc($res)) {
                    $center_id = (int) ($row['center_id'] ?? 0);
                    if ($center_id === 0) {
                        $center_name = 'No Center';
                        $center_prefix = '';
                    } else {
                        $center_name = $row['center_name'] ?? '';
                        $center_prefix = $row['center_prefix'] ?? '';
                    }
                    if (!isset($grouped[$center_id])) {
                        $grouped[$center_id] = [
                            'center_id' => $center_id,
                            'name' => $center_name,
                            'prefix' => $center_prefix,
                            'teams' => [],
                        ];
                    }
                    $grouped[$center_id]['teams'][] = [
                        'id' => (int) ($row['value'] ?? 0),
                        'name' => $row['name'] ?? '',
                    ];
                }
                $teams_by_center = array_values($grouped);
            }
            $teams = [];
            foreach ($teams_by_center as $center) {
                foreach ($center['teams'] as $t) {
                    $teams[] = $t;
                }
            }
            echo json_encode([
                'success' => true,
                'teams' => $teams,
                'teams_by_center' => $teams_by_center,
            ]);
            break;

        case 'create':
            $title = $_POST['title'] ?? '';
            $description = $_POST['description'] ?? '';
            $category = $_POST['category'] ?? '';
            $defaultImpact = $_POST['default_impact'] ?? '';
            $defaultLikelihood = $_POST['default_likelihood'] ?? '';
            $isActive = isset($_POST['is_active']) ? 1 : 0;

            $residualImpact = $_POST['residual_impact'] ?? '';
            $residualLikelihood = $_POST['residual_likelihood'] ?? '';
            $currentControlMeasure = $_POST['current_control_measure'] ?? '';
            $additionalControlMeasure = $_POST['additional_control_measure'] ?? '';
            $implementationTime = $_POST['implementation_time'] ?? '';
            $implementationTeamId = (int) ($_POST['implementation_team_id'] ?? 0);

            if (empty($title) || empty($category) || empty($defaultImpact) || empty($defaultLikelihood)) {
                echo json_encode(['success' => false, 'message' => 'Required fields are missing']);
                break;
            }

            if (!vrm_is_valid_risk_template_category($category)) {
                echo json_encode(['success' => false, 'message' => 'Invalid risk template category']);
                break;
            }

            $columns = ['title', 'description', 'category', 'default_impact', 'default_likelihood', 'is_active'];
            $values = [$title, $description, $category, $defaultImpact, $defaultLikelihood, $isActive];
            $types = 'sssssi';
            if (vrt_has_column($db, 'residual_impact')) {
                $columns[] = 'residual_impact';
                $values[] = $residualImpact !== '' ? $residualImpact : $defaultImpact;
                $types .= 's';
            }
            if (vrt_has_column($db, 'residual_likelihood')) {
                $columns[] = 'residual_likelihood';
                $values[] = $residualLikelihood !== '' ? $residualLikelihood : $defaultLikelihood;
                $types .= 's';
            }
            if (vrt_has_column($db, 'current_control_measure')) {
                $columns[] = 'current_control_measure';
                $values[] = $currentControlMeasure;
                $types .= 's';
            }
            if (vrt_has_column($db, 'additional_control_measure')) {
                $columns[] = 'additional_control_measure';
                $values[] = $additionalControlMeasure;
                $types .= 's';
            }
            if (vrt_has_column($db, 'implementation_time')) {
                $columns[] = 'implementation_time';
                $values[] = $implementationTime;
                $types .= 's';
            }
            if (vrt_has_column($db, 'implementation_team_id')) {
                $columns[] = 'implementation_team_id';
                $values[] = $implementationTeamId > 0 ? $implementationTeamId : 0;
                $types .= 'i';
            }
            $placeholders = implode(', ', array_fill(0, count($columns), '?'));
            $query = "INSERT INTO vendor_risk_templates (" . implode(', ', $columns) . ") VALUES ({$placeholders})";
            $stmt = mysqli_prepare($db, $query);
            if ($stmt === false) {
                echo json_encode(['success' => false, 'message' => 'Failed to prepare create statement']);
                break;
            }
            $bindOk = @mysqli_stmt_bind_param($stmt, $types, ...$values);
            if ($bindOk === false) {
                echo json_encode(['success' => false, 'message' => 'Failed to bind create parameters']);
                break;
            }

            if (mysqli_stmt_execute($stmt)) {
                echo json_encode(['success' => true, 'message' => 'Template created successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to create template']);
            }
            break;

        case 'update':
            $templateId = (int)$_POST['template_id'];
            $title = $_POST['title'] ?? '';
            $description = $_POST['description'] ?? '';
            $category = $_POST['category'] ?? '';
            $defaultImpact = $_POST['default_impact'] ?? '';
            $defaultLikelihood = $_POST['default_likelihood'] ?? '';
            $isActive = isset($_POST['is_active']) ? 1 : 0;
            $residualImpact = $_POST['residual_impact'] ?? '';
            $residualLikelihood = $_POST['residual_likelihood'] ?? '';
            $currentControlMeasure = $_POST['current_control_measure'] ?? '';
            $additionalControlMeasure = $_POST['additional_control_measure'] ?? '';
            $implementationTime = $_POST['implementation_time'] ?? '';
            $implementationTeamId = (int) ($_POST['implementation_team_id'] ?? 0);

            if (empty($title) || empty($category) || empty($defaultImpact) || empty($defaultLikelihood)) {
                echo json_encode(['success' => false, 'message' => 'Required fields are missing']);
                break;
            }

            if (!vrm_is_valid_risk_template_category($category)) {
                echo json_encode(['success' => false, 'message' => 'Invalid risk template category']);
                break;
            }

            $sets = [
                'title = ?',
                'description = ?',
                'category = ?',
                'default_impact = ?',
                'default_likelihood = ?',
                'is_active = ?',
            ];
            $values = [$title, $description, $category, $defaultImpact, $defaultLikelihood, $isActive];
            $types = 'sssssi';
            if (vrt_has_column($db, 'residual_impact')) {
                $sets[] = 'residual_impact = ?';
                $values[] = $residualImpact !== '' ? $residualImpact : $defaultImpact;
                $types .= 's';
            }
            if (vrt_has_column($db, 'residual_likelihood')) {
                $sets[] = 'residual_likelihood = ?';
                $values[] = $residualLikelihood !== '' ? $residualLikelihood : $defaultLikelihood;
                $types .= 's';
            }
            if (vrt_has_column($db, 'current_control_measure')) {
                $sets[] = 'current_control_measure = ?';
                $values[] = $currentControlMeasure;
                $types .= 's';
            }
            if (vrt_has_column($db, 'additional_control_measure')) {
                $sets[] = 'additional_control_measure = ?';
                $values[] = $additionalControlMeasure;
                $types .= 's';
            }
            if (vrt_has_column($db, 'implementation_time')) {
                $sets[] = 'implementation_time = ?';
                $values[] = $implementationTime;
                $types .= 's';
            }
            if (vrt_has_column($db, 'implementation_team_id')) {
                $sets[] = 'implementation_team_id = ?';
                $values[] = $implementationTeamId > 0 ? $implementationTeamId : 0;
                $types .= 'i';
            }
            $query = "UPDATE vendor_risk_templates SET " . implode(', ', $sets) . " WHERE id = ?";
            $values[] = $templateId;
            $types .= 'i';
            $stmt = mysqli_prepare($db, $query);
            if ($stmt === false) {
                echo json_encode(['success' => false, 'message' => 'Failed to prepare update statement']);
                break;
            }
            if (!mysqli_stmt_bind_param($stmt, $types, ...$values)) {
                echo json_encode(['success' => false, 'message' => 'Failed to bind update parameters']);
                break;
            }

            try {
                $executed = mysqli_stmt_execute($stmt);
            } catch (mysqli_sql_exception $e) {
                echo json_encode(['success' => false, 'message' => 'Failed to update template: ' . $e->getMessage()]);
                break;
            }

            if ($executed) {
                echo json_encode(['success' => true, 'message' => 'Template updated successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to update template: ' . mysqli_stmt_error($stmt)]);
            }
            break;

        case 'delete':
            $templateId = (int) ($_POST['id'] ?? 0);
            if ($templateId <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid template id']);
                break;
            }
            $cntRes = mysqli_query($db, 'SELECT COUNT(*) AS c FROM vendor_risk_items WHERE template_risk_id = ' . $templateId);
            $count = 0;
            if ($cntRes && ($cr = mysqli_fetch_assoc($cntRes))) {
                $count = (int) $cr['c'];
            }
            if ($count > 0) {
                echo json_encode(['success' => false, 'message' => 'Cannot delete template - it is being used in risk assessments']);
                break;
            }
            $query = "DELETE FROM vendor_risk_templates WHERE id = ?";
            $stmt = mysqli_prepare($db, $query);
            if ($stmt === false) {
                echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($db)]);
                break;
            }
            mysqli_stmt_bind_param($stmt, "i", $templateId);
            if (mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) > 0) {
                echo json_encode(['success' => true, 'message' => 'Template deleted successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to delete template']);
            }
            break;

        case 'category_counts':
            $counts = [];
            foreach (vrm_risk_template_category_names() as $category) {
                $query = 'SELECT COUNT(*) as count FROM vendor_risk_templates WHERE category = ? AND is_active = 1';
                $stmt = mysqli_prepare($db, $query);
                mysqli_stmt_bind_param($stmt, 's', $category);
                mysqli_stmt_execute($stmt);
                $result = mysqli_stmt_get_result($stmt);
                $row = mysqli_fetch_assoc($result);
                $key = function_exists('vrm_template_category_slug')
                    ? vrm_template_category_slug($category)
                    : strtolower($category);
                $counts[$key] = $row ? (int) $row['count'] : 0;
            }

            echo json_encode(['success' => true, 'counts' => $counts]);
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
            break;
    }

    mysqli_close($db);

