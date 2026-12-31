<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/vrm_risk_score.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_vendor_risk_item_display.php'));
    require_once(realpath(__DIR__ . '/../includes/risk_template_tables.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_assessment_editable.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_audit.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_risk_item_delete.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_risk_code.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_assessment_versioning.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_risk_item_changes.php'));

    $ctx = vrm_api_json_bootstrap('view');
    $db = $ctx['db'];
    $action = $ctx['action'];
    $currentUserId = (int)$ctx['user_id'];

    // Use remove_item in browser POST (some proxies/ad blockers strip action=delete).
    if ($action === 'remove_item') {
        $action = 'delete';
    }

    $mutating = in_array($action, ['create', 'update', 'delete', 'bulk_update'], true);
    if ($mutating) {
        vrm_verify_csrf();
    }

    header('Content-Type: application/json; charset=UTF-8');

    // PHP 8.1+ may default mysqli to throw on failed prepare/execute; that yields HTTP 500 with no JSON body.
    mysqli_report(MYSQLI_REPORT_OFF);

    /**
     * @return non-empty-string|false
     */
    function vrm_team_name_for_value(mysqli $db, int $teamValueId)
    {
        if ($teamValueId <= 0) {
            return false;
        }
        $stmt = mysqli_prepare($db, 'SELECT name FROM team WHERE `value` = ? LIMIT 1');
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 'i', $teamValueId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $name = false;
        if ($res && ($r = mysqli_fetch_assoc($res))) {
            $n = trim((string) ($r['name'] ?? ''));
            if ($n !== '') {
                $name = $n;
            }
        }
        mysqli_stmt_close($stmt);

        return $name;
    }

    function vrm_compose_custom_risk_owner_encoded(string $plainOwner, string $teamName, string $implementationTime): string
    {
        $plainOwner = trim($plainOwner);
        $teamName = trim($teamName);
        $implementationTime = trim($implementationTime);
        $tail = 'Team: ' . $teamName . ' | ETA: ' . $implementationTime;
        if ($plainOwner !== '') {
            return $plainOwner . ' | ' . $tail;
        }

        return $tail;
    }

    function vrm_normalize_coordinator_team_ids(mysqli $db, $postedIds): string
    {
        $ids = [];
        if (is_array($postedIds)) {
            foreach ($postedIds as $raw) {
                $id = (int) $raw;
                if ($id <= 0 || in_array($id, $ids, true)) {
                    continue;
                }
                if (vrm_team_name_for_value($db, $id) === false) {
                    continue;
                }
                $ids[] = $id;
            }
        }
        return implode(',', $ids);
    }

    /**
     * Ensure owner column can hold encoded "Owner | Team | ETA" strings.
     * Safe to call repeatedly (idempotent ALTER when still varchar(100)).
     */
    function vrm_ensure_vendor_risk_items_owner_length(mysqli $db): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $res = mysqli_query($db, "SHOW FULL COLUMNS FROM vendor_risk_items LIKE 'owner'");
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            return;
        }
        $type = strtolower((string) ($row['Type'] ?? ''));
        if (preg_match('/^varchar\((\d+)\)$/', $type, $m) && (int) $m[1] >= 500) {
            return;
        }
        if (strpos($type, 'text') !== false) {
            return;
        }
        @mysqli_query($db, 'ALTER TABLE vendor_risk_items MODIFY COLUMN owner VARCHAR(500) NULL DEFAULT NULL');
    }

    switch ($action) {
        case 'list':
            $assessmentId = vrm_sanitize_int($_POST['assessment_id'] ?? $_GET['assessment_id'] ?? 0, 1);
            vrm_require_assessment_access($db, $currentUserId, $assessmentId, 'access');
            vrm_ensure_assessment_risk_codes($db, $assessmentId);
            $riskItems = [];
            [$fragSelect, $fragJoin] = vrm_risk_items_template_display_sql_fragments($db);
            $query = "SELECT ri.*, rt.category as template_category{$fragSelect}
                     FROM vendor_risk_items ri
                     LEFT JOIN vendor_risk_templates rt ON ri.template_risk_id = rt.id
                     {$fragJoin}
                     WHERE ri.assessment_id = ?
                     ORDER BY (ri.template_risk_id IS NULL), rt.id, ri.id";
            $stmt = mysqli_prepare($db, $query);
            mysqli_stmt_bind_param($stmt, "i", $assessmentId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            
            while ($row = mysqli_fetch_assoc($result)) {
                vrm_augment_vendor_risk_item_row_scores($row);
                vrm_augment_risk_item_display_fields($row);
                vrm_resolve_coordinator_responsibility($db, $row);
                $row['risk_code_display'] = vrm_risk_item_display_id($row);
                $riskItems[] = $row;
            }
            
            echo json_encode(['success' => true, 'data' => $riskItems]);
            break;

        case 'get':
            $riskItemId = vrm_sanitize_int($_POST['id'] ?? 0, 1);
            $aidForCode = vrm_risk_item_assessment_id($db, $riskItemId);
            if ($aidForCode !== null && $aidForCode > 0) {
                vrm_ensure_assessment_risk_codes($db, $aidForCode);
            }
            $riskItem = vrm_require_risk_item_access($db, $currentUserId, $riskItemId, 'view');
            vrm_augment_vendor_risk_item_row_scores($riskItem);
            vrm_augment_risk_item_display_fields($riskItem);
            vrm_resolve_coordinator_responsibility($db, $riskItem);
            $riskItem['risk_code_display'] = vrm_risk_item_display_id($riskItem);
            unset($riskItem['_assessment']);
            echo json_encode(['success' => true, 'risk_item' => $riskItem]);
            break;

        case 'create':
            $assessmentId = vrm_sanitize_int($_POST['assessment_id'] ?? 0, 1);
            vrm_require_assessment_access($db, $currentUserId, $assessmentId, 'edit');
            $title = $_POST['title'] ?? '';
            $description = $_POST['description'] ?? '';
            $inherentImpact = $_POST['inherent_impact'] ?? '';
            $inherentLikelihood = $_POST['inherent_likelihood'] ?? '';
            $owner = trim((string) ($_POST['owner'] ?? ''));
            $status = $_POST['status'] ?? 'Open';
            $residualImpact = $_POST['residual_impact'] ?? null;
            $residualLikelihood = $_POST['residual_likelihood'] ?? null;
            $control = $_POST['control'] ?? '';
            $mitigation = $_POST['mitigation'] ?? '';
            // Implementation team is metadata on the risk item. Editors already passed
            // assessment edit RBAC; validate team exists below (not COORDINATOR-only scope).
            $teamId = vrm_sanitize_int($_POST['team_id'] ?? 0, 0);
            $implementationTime = trim((string)($_POST['implementation_time'] ?? ''));

            if (empty($assessmentId) || empty($title) || empty($inherentImpact) || empty($inherentLikelihood)) {
                echo json_encode(['success' => false, 'message' => 'Required fields are missing']);
                break;
            }

            $editGuard = vrm_risk_items_assessment_edit_guard_message($db, $assessmentId);
            if ($editGuard !== null) {
                echo json_encode(['success' => false, 'message' => $editGuard]);
                break;
            }

            if (trim((string) $description) === '') {
                echo json_encode(['success' => false, 'message' => 'Description is required']);
                break;
            }
            if (trim((string) $owner) === '') {
                echo json_encode(['success' => false, 'message' => 'Risk Owner is required']);
                break;
            }
            if ($teamId <= 0) {
                echo json_encode(['success' => false, 'message' => 'Team is required']);
                break;
            }
            if ($implementationTime === '') {
                echo json_encode(['success' => false, 'message' => 'Implementation time is required']);
                break;
            }
            if (trim((string) $control) === '' || trim((string) $mitigation) === '') {
                echo json_encode(['success' => false, 'message' => 'Biện pháp xử lý đang áp dụng và bổ sung là bắt buộc']);
                break;
            }
            if ($residualImpact === null || $residualImpact === '' || $residualLikelihood === null || $residualLikelihood === '') {
                echo json_encode(['success' => false, 'message' => 'Residual Impact and Residual Likelihood are required']);
                break;
            }

            $teamName = vrm_team_name_for_value($db, $teamId);
            if ($teamName === false) {
                echo json_encode(['success' => false, 'message' => 'Invalid team selection']);
                break;
            }
            $owner = vrm_compose_custom_risk_owner_encoded($owner, $teamName, $implementationTime);
            vrm_ensure_vendor_risk_items_owner_length($db);

            // Create custom risk (template_risk_id = NULL) with optional risk_code allocation.
            $supportsCode = vrm_vendor_risk_items_supports_risk_code($db);
            $useTx = $supportsCode;
            if ($useTx) {
                mysqli_begin_transaction($db);
            }

            $alloc = null;
            if ($supportsCode) {
                $alloc = vrm_allocate_next_risk_code($db, $assessmentId);
                if ($alloc === null) {
                    if ($useTx) {
                        mysqli_rollback($db);
                    }
                    echo json_encode(['success' => false, 'message' => 'Failed to allocate risk code']);
                    break;
                }
            }
            $coordinatorIds = vrm_normalize_coordinator_team_ids($db, $_POST['coordinator_team_id'] ?? []);

            $codePrefix = $supportsCode && $alloc !== null
                ? 'assessment_id, seq_no, risk_code, template_risk_id, '
                : 'assessment_id, template_risk_id, ';
            $codeValues = $supportsCode && $alloc !== null
                ? '?, ?, ?, NULL, '
                : '?, NULL, ';

            $query = "INSERT INTO vendor_risk_items 
                     ({$codePrefix}title, description, inherent_impact, inherent_likelihood,
                      residual_impact, residual_likelihood, control, mitigation, owner, status) 
                     VALUES ({$codeValues}?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = mysqli_prepare($db, $query);
            $usingLegacy = false;
            if ($stmt) {
                if ($supportsCode && $alloc !== null) {
                    $seqNo = (int) $alloc['seq_no'];
                    $riskCode = (string) $alloc['risk_code'];
                    $okBind = @mysqli_stmt_bind_param(
                        $stmt,
                        'iisssssssssss',
                        $assessmentId,
                        $seqNo,
                        $riskCode,
                        $title,
                        $description,
                        $inherentImpact,
                        $inherentLikelihood,
                        $residualImpact,
                        $residualLikelihood,
                        $control,
                        $mitigation,
                        $owner,
                        $status
                    );
                } else {
                    $okBind = @mysqli_stmt_bind_param(
                        $stmt,
                        'issssssssss',
                        $assessmentId,
                        $title,
                        $description,
                        $inherentImpact,
                        $inherentLikelihood,
                        $residualImpact,
                        $residualLikelihood,
                        $control,
                        $mitigation,
                        $owner,
                        $status
                    );
                }
                if (!$okBind) {
                    mysqli_stmt_close($stmt);
                    $stmt = null;
                }
            }
            if (!$stmt) {
                $usingLegacy = true;
                $legacyPrefix = $supportsCode && $alloc !== null
                    ? 'assessment_id, seq_no, risk_code, template_risk_id, '
                    : 'assessment_id, template_risk_id, ';
                $legacyValues = $supportsCode && $alloc !== null
                    ? '?, ?, ?, NULL, '
                    : '?, NULL, ';
                $legacyQuery = "INSERT INTO vendor_risk_items
                               ({$legacyPrefix}title, description, inherent_impact, inherent_likelihood, owner, status)
                               VALUES ({$legacyValues}?, ?, ?, ?, ?, ?)";
                $stmt = mysqli_prepare($db, $legacyQuery);
                if ($stmt) {
                    if ($supportsCode && $alloc !== null) {
                        $seqNo = (int) $alloc['seq_no'];
                        $riskCode = (string) $alloc['risk_code'];
                        $okLegacyBind = @mysqli_stmt_bind_param(
                            $stmt,
                            'iisssssss',
                            $assessmentId,
                            $seqNo,
                            $riskCode,
                            $title,
                            $description,
                            $inherentImpact,
                            $inherentLikelihood,
                            $owner,
                            $status
                        );
                    } else {
                        $okLegacyBind = @mysqli_stmt_bind_param(
                            $stmt,
                            'isssssss',
                            $assessmentId,
                            $title,
                            $description,
                            $inherentImpact,
                            $inherentLikelihood,
                            $owner,
                            $status
                        );
                    }
                    if (!$okLegacyBind) {
                        mysqli_stmt_close($stmt);
                        $stmt = null;
                    }
                }
            }
            if (!$stmt) {
                if ($useTx) {
                    mysqli_rollback($db);
                }
                echo json_encode([
                    'success' => false,
                    'message' => 'Failed to prepare create statement: ' . mysqli_error($db),
                ]);
                break;
            }

            $execOk = false;
            $execErr = '';
            try {
                $execOk = mysqli_stmt_execute($stmt);
                if (!$execOk) {
                    $execErr = mysqli_stmt_error($stmt) ?: mysqli_error($db);
                }
            } catch (Throwable $e) {
                $execOk = false;
                $execErr = $e->getMessage();
            }

            if ($execOk) {
                $newId = (int) mysqli_insert_id($db);
                if ($newId > 0 && vrm_table_has_column($db, 'vendor_risk_items', 'team_id')) {
                    $u = mysqli_prepare($db, 'UPDATE vendor_risk_items SET team_id = ?, implementation_team_id = ? WHERE id = ?');
                    if ($u) {
                        mysqli_stmt_bind_param($u, 'iii', $teamId, $teamId, $newId);
                        mysqli_stmt_execute($u);
                        mysqli_stmt_close($u);
                    }
                }
                if ($newId > 0 && $coordinatorIds !== '') {
                    $uc = mysqli_prepare($db, 'UPDATE vendor_risk_items SET coordinator_team_ids = ? WHERE id = ?');
                    if ($uc) {
                        mysqli_stmt_bind_param($uc, 'si', $coordinatorIds, $newId);
                        mysqli_stmt_execute($uc);
                        mysqli_stmt_close($uc);
                    }
                }
                if ($useTx) {
                    if (!mysqli_commit($db)) {
                        mysqli_rollback($db);
                        echo json_encode(['success' => false, 'message' => 'Failed to commit risk create']);
                        break;
                    }
                }
                log_audit_event($currentUserId, 'vendor_risk_item_create', 'vendor_risk_item', $newId, null, [
                    'assessment_id' => $assessmentId,
                    'title' => $title,
                    'team_id' => $teamId,
                    'risk_code' => $alloc['risk_code'] ?? null,
                ]);
                vrm_version_on_reviewer_edit($db, $assessmentId, $currentUserId);
                echo json_encode([
                    'success' => true,
                    'message' => 'Custom risk created successfully',
                    'id' => $newId,
                    'risk_code' => $alloc['risk_code'] ?? null,
                ]);
            } else {
                if ($useTx) {
                    mysqli_rollback($db);
                }
                error_log('[VRM] custom risk create failed: ' . $execErr . ' owner_len=' . strlen($owner));
                $msg = 'Failed to create custom risk';
                if ($execErr !== '') {
                    if (stripos($execErr, 'Data too long') !== false && stripos($execErr, 'owner') !== false) {
                        $msg = 'Failed to create custom risk: owner/team/ETA text is too long for the database column';
                    } else {
                        $msg .= ': ' . $execErr;
                    }
                }
                echo json_encode(['success' => false, 'message' => $msg]);
            }
            break;

        case 'update':
            $riskItemId = vrm_sanitize_int($_POST['risk_item_id'] ?? 0, 1);
            $existing = vrm_require_risk_item_access($db, $currentUserId, $riskItemId, 'edit');
            unset($existing['_assessment']);
            $isCustom = isset($_POST['is_custom_risk']) && (string) $_POST['is_custom_risk'] === '1';
            $title = $_POST['title'] ?? '';
            $description = $_POST['description'] ?? '';
            $inherentImpact = $_POST['inherent_impact'] ?? '';
            $inherentLikelihood = $_POST['inherent_likelihood'] ?? '';
            $residualImpact = $_POST['residual_impact'] ?? null;
            $residualLikelihood = $_POST['residual_likelihood'] ?? null;
            $control = $_POST['control'] ?? '';
            $mitigation = $_POST['mitigation'] ?? '';
            $owner = $_POST['owner'] ?? '';
            $status = $_POST['status'] ?? 'Open';

            if (empty($riskItemId) || empty($title)) {
                echo json_encode(['success' => false, 'message' => 'Required fields are missing']);
                break;
            }

            $itemAssessmentId = (int)($existing['assessment_id'] ?? 0);
            $postedAid = vrm_sanitize_int($_POST['assessment_id'] ?? 0, 0);
            if ($postedAid > 0 && $postedAid !== $itemAssessmentId) {
                vrm_rbac_deny_json('Risk item does not belong to this assessment', 403);
            }

            if ($isCustom) {
                if (trim((string) $description) === '') {
                    echo json_encode(['success' => false, 'message' => 'Description is required']);
                    break;
                }
                if ($inherentImpact === '' || $inherentLikelihood === '') {
                    echo json_encode(['success' => false, 'message' => 'Inherent Impact and Inherent Likelihood are required']);
                    break;
                }
                if (trim((string) $owner) === '') {
                    echo json_encode(['success' => false, 'message' => 'Risk Owner is required']);
                    break;
                }
                $teamId = (int) ($_POST['team_id'] ?? 0);
                if ($teamId <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Team is required']);
                    break;
                }
                $implementationTime = trim((string) ($_POST['implementation_time'] ?? ''));
                if ($implementationTime === '') {
                    echo json_encode(['success' => false, 'message' => 'Implementation time is required']);
                    break;
                }
                if (trim((string) $control) === '' || trim((string) $mitigation) === '') {
                    echo json_encode(['success' => false, 'message' => 'Biện pháp xử lý đang áp dụng và bổ sung là bắt buộc']);
                    break;
                }
                if ($residualImpact === null || $residualImpact === '' || $residualLikelihood === null || $residualLikelihood === '') {
                    echo json_encode(['success' => false, 'message' => 'Residual Impact and Residual Likelihood are required']);
                    break;
                }
                $plainOwner = trim((string) $owner);
                $teamName = vrm_team_name_for_value($db, $teamId);
                if ($teamName === false) {
                    echo json_encode(['success' => false, 'message' => 'Invalid team selection']);
                    break;
                }
                vrm_ensure_vendor_risk_items_owner_length($db);
                $owner = vrm_compose_custom_risk_owner_encoded($plainOwner, $teamName, $implementationTime);
            } else {
                if (trim((string) $description) === '') {
                    echo json_encode(['success' => false, 'message' => 'Description is required']);
                    break;
                }
                if ($inherentImpact === '' || $inherentLikelihood === '') {
                    echo json_encode(['success' => false, 'message' => 'Inherent Impact and Inherent Likelihood are required']);
                    break;
                }
                if (trim((string) $owner) === '') {
                    echo json_encode(['success' => false, 'message' => 'Risk Owner is required']);
                    break;
                }
                $teamId = (int) ($_POST['team_id'] ?? 0);
                if ($teamId <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Team is required']);
                    break;
                }
                $implementationTime = trim((string) ($_POST['implementation_time'] ?? ''));
                if ($implementationTime === '') {
                    echo json_encode(['success' => false, 'message' => 'Implementation time is required']);
                    break;
                }
                if (trim((string) $control) === '' || trim((string) $mitigation) === '') {
                    echo json_encode(['success' => false, 'message' => 'Control Measures and Mitigation Strategies are required']);
                    break;
                }
                if ($residualImpact === null || $residualImpact === '' || $residualLikelihood === null || $residualLikelihood === '') {
                    echo json_encode(['success' => false, 'message' => 'Residual Impact and Residual Likelihood are required']);
                    break;
                }
                $plainOwner = trim((string) $owner);
                $teamName = vrm_team_name_for_value($db, $teamId);
                if ($teamName === false) {
                    echo json_encode(['success' => false, 'message' => 'Invalid team selection']);
                    break;
                }
                vrm_ensure_vendor_risk_items_owner_length($db);
                $owner = vrm_compose_custom_risk_owner_encoded($plainOwner, $teamName, $implementationTime);
            }

            // No UI for current impact/likelihood; keep DB aligned with inherent.
            $currentImpact = $inherentImpact;
            $currentLikelihood = $inherentLikelihood;
            $coordinatorIdsUpdate = vrm_normalize_coordinator_team_ids($db, $_POST['coordinator_team_id'] ?? []);
            if (empty($coordinatorIdsUpdate)) {
                echo json_encode(['success' => false, 'message' => 'Vui lòng chọn ít nhất một team trong Trách nhiệm phối hợp']);
                break;
            }

            $query = "UPDATE vendor_risk_items 
                     SET title = ?, description = ?, inherent_impact = ?, inherent_likelihood = ?, 
                         current_impact = ?, current_likelihood = ?, residual_impact = ?, residual_likelihood = ?,
                         control = ?, mitigation = ?, owner = ?, status = ?, coordinator_team_ids = ?,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?";
            $stmt = mysqli_prepare($db, $query);
            mysqli_stmt_bind_param($stmt, "sssssssssssssi", 
                $title, $description, $inherentImpact, $inherentLikelihood, 
                $currentImpact, $currentLikelihood, $residualImpact, $residualLikelihood,
                $control, $mitigation, $owner, $status, $coordinatorIdsUpdate, $riskItemId);
            
            if (mysqli_stmt_execute($stmt)) {
                $newRow = array_merge($existing, [
                    'title' => $title,
                    'description' => $description,
                    'inherent_impact' => $inherentImpact,
                    'inherent_likelihood' => $inherentLikelihood,
                    'current_impact' => $currentImpact,
                    'current_likelihood' => $currentLikelihood,
                    'residual_impact' => $residualImpact,
                    'residual_likelihood' => $residualLikelihood,
                    'control' => $control,
                    'mitigation' => $mitigation,
                    'owner' => $owner,
                    'status' => $status,
                    'coordinator_team_ids' => $coordinatorIdsUpdate,
                ]);
                $changeReason = isset($_POST['change_reason']) ? trim((string) $_POST['change_reason']) : '';
                vrm_record_risk_item_changes(
                    $db,
                    $itemAssessmentId,
                    $riskItemId,
                    $currentUserId,
                    $existing,
                    $newRow,
                    $changeReason !== '' ? $changeReason : null
                );
                log_audit_event($currentUserId, 'vendor_risk_item_update', 'vendor_risk_item', $riskItemId,
                    vrm_pick_allowed_fields($existing, vrm_risk_item_allowed_fields()),
                    vrm_pick_allowed_fields([
                        'title' => $title,
                        'team_id' => $teamId ?? ($existing['team_id'] ?? 0),
                    ], vrm_risk_item_allowed_fields())
                );
                $versionAssessmentId = (int) ($existing['assessment_id'] ?? 0);
                if ($versionAssessmentId > 0) {
                    vrm_version_on_reviewer_edit($db, $versionAssessmentId, $currentUserId);
                }
                echo json_encode(['success' => true, 'message' => 'Risk item updated successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to update risk item']);
            }
            break;

        case 'delete':
            $riskItemId = vrm_sanitize_int($_POST['id'] ?? $_POST['risk_item_id'] ?? 0, 1);
            error_log(sprintf(
                '[VRM API DELETE] uid=%d risk_item_id=%d assessment_id_post=%s',
                $currentUserId,
                $riskItemId,
                (string) ($_POST['assessment_id'] ?? '')
            ));
            $delResult = vrm_delete_vendor_risk_item($db, $currentUserId, $riskItemId);
            if (!empty($delResult['success'])) {
                $delAssessmentId = (int) ($delResult['assessment_id'] ?? 0);
                if ($delAssessmentId > 0) {
                    vrm_version_on_reviewer_edit($db, $delAssessmentId, $currentUserId);
                }
            }
            echo json_encode([
                'success' => !empty($delResult['success']),
                'message' => $delResult['message'] ?? ($delResult['success'] ? 'Risk item deleted successfully' : 'Delete failed'),
                'assessment_id' => (int) ($delResult['assessment_id'] ?? 0),
            ]);
            break;

        case 'bulk_update':
            $assessmentId = vrm_sanitize_int($_POST['assessment_id'] ?? 0, 1);
            $riskItemsData = json_decode($_POST['risk_items'] ?? '[]', true);

            if ($assessmentId <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid assessment id']);
                break;
            }

            vrm_require_assessment_access($db, $currentUserId, $assessmentId, 'edit');

            $editGuardBulk = vrm_risk_items_assessment_edit_guard_message($db, $assessmentId);
            if ($editGuardBulk !== null) {
                echo json_encode(['success' => false, 'message' => $editGuardBulk]);
                break;
            }

            if (empty($riskItemsData) || !is_array($riskItemsData)) {
                echo json_encode(['success' => false, 'message' => 'No risk items data provided']);
                break;
            }

            $pendingUpdates = [];
            foreach ($riskItemsData as $itemData) {
                if (!is_array($itemData)) {
                    vrm_log_unauthorized_access('bulk_update', $assessmentId, ['reason' => 'invalid_item_payload']);
                    vrm_rbac_deny_json('Invalid risk item payload', 403);
                }

                $riskItemId = vrm_sanitize_int($itemData['id'] ?? 0, 1);
                $existing = vrm_require_risk_item_access($db, $currentUserId, $riskItemId, 'edit');
                if ((int)($existing['assessment_id'] ?? 0) !== $assessmentId) {
                    vrm_log_unauthorized_access('bulk_update', $riskItemId, [
                        'entity_type' => 'vendor_risk_item',
                        'assessment_id' => $assessmentId,
                        'reason' => 'assessment_mismatch',
                    ]);
                    vrm_rbac_deny_json('Risk item does not belong to this assessment', 403);
                }

                $assessmentCtx = $existing['_assessment'] ?? vrm_assessment_load_context($db, $assessmentId);
                if (!$assessmentCtx || !rbac_can_edit_vrm_assessment($currentUserId, $assessmentCtx)) {
                    vrm_log_unauthorized_access('bulk_update', $riskItemId, [
                        'entity_type' => 'vendor_risk_item',
                        'assessment_id' => $assessmentId,
                    ]);
                    vrm_rbac_deny_json('Assessment is not editable', 403);
                }

                unset($existing['_assessment']);
                $pendingUpdates[] = [
                    'existing' => $existing,
                    'data' => $itemData,
                    'id' => $riskItemId,
                ];
            }

            $updatedCount = 0;
            $errors = [];

            foreach ($pendingUpdates as $entry) {
                $riskItemId = $entry['id'];
                $itemData = $entry['data'];
                $existing = $entry['existing'];

                $currentImpact = $itemData['current_impact'] ?? null;
                $currentLikelihood = $itemData['current_likelihood'] ?? null;
                $residualImpact = $itemData['residual_impact'] ?? null;
                $residualLikelihood = $itemData['residual_likelihood'] ?? null;
                $control = $itemData['control'] ?? '';
                $mitigation = $itemData['mitigation'] ?? '';
                $owner = $itemData['owner'] ?? '';
                $status = $itemData['status'] ?? 'Open';

                $query = "UPDATE vendor_risk_items 
                         SET current_impact = ?, current_likelihood = ?, residual_impact = ?, residual_likelihood = ?,
                             control = ?, mitigation = ?, owner = ?, status = ?,
                             updated_at = CURRENT_TIMESTAMP
                         WHERE id = ? AND assessment_id = ?";
                $stmt = mysqli_prepare($db, $query);
                mysqli_stmt_bind_param($stmt, 'ssssssssii',
                    $currentImpact, $currentLikelihood, $residualImpact, $residualLikelihood,
                    $control, $mitigation, $owner, $status, $riskItemId, $assessmentId);

                if (mysqli_stmt_execute($stmt)) {
                    $newRow = array_merge($existing, [
                        'current_impact' => $currentImpact,
                        'current_likelihood' => $currentLikelihood,
                        'residual_impact' => $residualImpact,
                        'residual_likelihood' => $residualLikelihood,
                        'control' => $control,
                        'mitigation' => $mitigation,
                        'owner' => $owner,
                        'status' => $status,
                    ]);
                    // Bulk path may not change inherent enums; keep likelihood/impact from existing unless provided.
                    if (isset($itemData['inherent_impact'])) {
                        $newRow['inherent_impact'] = $itemData['inherent_impact'];
                    }
                    if (isset($itemData['inherent_likelihood'])) {
                        $newRow['inherent_likelihood'] = $itemData['inherent_likelihood'];
                    }
                    if (isset($itemData['title'])) {
                        $newRow['title'] = $itemData['title'];
                    }
                    if (isset($itemData['description'])) {
                        $newRow['description'] = $itemData['description'];
                    }
                    vrm_record_risk_item_changes(
                        $db,
                        $assessmentId,
                        $riskItemId,
                        $currentUserId,
                        $existing,
                        $newRow,
                        isset($itemData['change_reason']) ? (string) $itemData['change_reason'] : null
                    );
                    log_audit_event(
                        $currentUserId,
                        'vendor_risk_item_update',
                        'vendor_risk_item',
                        $riskItemId,
                        vrm_pick_allowed_fields($existing, vrm_risk_item_allowed_fields()),
                        vrm_pick_allowed_fields([
                            'current_impact' => $currentImpact,
                            'current_likelihood' => $currentLikelihood,
                            'residual_impact' => $residualImpact,
                            'residual_likelihood' => $residualLikelihood,
                            'control' => $control,
                            'mitigation' => $mitigation,
                            'owner' => $owner,
                            'status' => $status,
                        ], vrm_risk_item_allowed_fields())
                    );
                    $updatedCount++;
                } else {
                    $errors[] = 'Failed to update risk item ID: ' . $riskItemId;
                }
            }

            if (empty($errors)) {
                if ($updatedCount > 0) {
                    vrm_version_on_reviewer_edit($db, $assessmentId, $currentUserId);
                }
                echo json_encode(['success' => true, 'message' => "$updatedCount risk items updated successfully"]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Some updates failed', 'errors' => $errors]);
            }
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
            break;
    }

    // Close database connection
    mysqli_close($db);
?>
