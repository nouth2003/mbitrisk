<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/risk_template_tables.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_risk_code.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_risk_score.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_assessment_submit_rules.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_assessment_approval.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_audit.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_approval_engine.php'));
    require_once(realpath(__DIR__ . '/../../includes/notifications.php'));

    $ctx = vrm_api_json_bootstrap('view');
    $db = $ctx['db'];
    $action = $ctx['action'];
    $currentUserId = (int)$ctx['user_id'];

    /**
     * Parse additional stakeholder user id from request.
     * Returns null when empty. Returns -1 when invalid.
     */
    function vrm_parse_additional_stakeholder_user_id(mysqli $db): ?int
    {
        if (!vrm_table_has_column($db, 'vendor_risk_assessments', 'additional_stakeholder_user_id')) {
            return null;
        }

        $raw = $_POST['additional_stakeholder_user_id'] ?? '';
        if ($raw === '' || $raw === null) {
            return null;
        }

        $uid = (int) $raw;
        if ($uid <= 0) {
            return -1;
        }

        $q = mysqli_prepare($db, 'SELECT `value` FROM `user` WHERE `value` = ? LIMIT 1');
        if ($q === false) {
            return -1;
        }
        mysqli_stmt_bind_param($q, 'i', $uid);
        mysqli_stmt_execute($q);
        $res = mysqli_stmt_get_result($q);
        $exists = $res ? (mysqli_fetch_assoc($res) !== null) : false;

        return $exists ? $uid : -1;
    }

    if (in_array($action, ['create', 'update', 'submit'], true)) {
        vrm_verify_csrf();
    }

    switch ($action) {
        case 'list':
            $assessments = vrm_get_assessments($db, $currentUserId, ['vendors_list' => true]);
            echo json_encode(['success' => true, 'operation' => 'list', 'data' => $assessments]);
            break;

        case 'get':
            $assessmentId = (int) $_POST['id'];
            $assessment = vrm_require_view_assessment($db, $currentUserId, $assessmentId, 'get_assessment');
            echo json_encode(['success' => true, 'operation' => 'get', 'assessment' => $assessment]);
            break;

        case 'create':
            if (!rbac_can_create_vrm_assessment($currentUserId)) {
                vrm_rbac_deny_json();
            }
            $vendorId = (int)$_POST['vendor_id'];
            $assessmentName = $_POST['assessment_name'] ?? '';
            $assessmentYear = (int)$_POST['assessment_year'];
            $requestedBy = $_SESSION['uid'] ?? 1; // Get current user ID
            $templateTableId = (int) ($_POST['template_table_id'] ?? 0);
            $additionalStakeholderUserId = vrm_parse_additional_stakeholder_user_id($db);
            $implementationTeamId = (int) ($_POST['implementation_team_id'] ?? 0);

            if (empty($assessmentName) || empty($assessmentYear)) {
                echo json_encode(['success' => false, 'message' => 'Required fields are missing']);
                break;
            }
            if ($additionalStakeholderUserId === null) {
                echo json_encode(['success' => false, 'message' => 'Additional stakeholder is required']);
                break;
            }
            if ($additionalStakeholderUserId === -1) {
                echo json_encode(['success' => false, 'message' => 'Additional stakeholder is invalid']);
                break;
            }

            if ($vendorId > 0 && !vrm_user_can_access_vendor($db, $currentUserId, $vendorId) && !rbac_can_admin_vrm($currentUserId)) {
                vrm_log_unauthorized_access('create_assessment_vendor', $vendorId);
                vrm_rbac_deny_json('Vendor not found', 404);
            }

            // Start transaction
            mysqli_begin_transaction($db);

            try {
                // Create assessment (risk_template_table_id set via UPDATE when column exists / template set chosen)
                if (vrm_table_has_column($db, 'vendor_risk_assessments', 'additional_stakeholder_user_id')) {
                    $vendorIdForInsert = $vendorId > 0 ? $vendorId : null;
                    $query = "INSERT INTO vendor_risk_assessments (vendor_id, assessment_name, assessment_year, status, requested_by, additional_stakeholder_user_id, implementation_team_id) 
                             VALUES (?, ?, ?, 'Draft', ?, ?, ?)";
                    $stmt = mysqli_prepare($db, $query);
                    mysqli_stmt_bind_param($stmt, "isiiii", $vendorIdForInsert, $assessmentName, $assessmentYear, $requestedBy, $additionalStakeholderUserId, $implementationTeamId);
                } else {
                    $query = "INSERT INTO vendor_risk_assessments (vendor_id, assessment_name, assessment_year, status, requested_by) 
                             VALUES (?, ?, ?, 'Draft', ?)";
                    $stmt = mysqli_prepare($db, $query);
                    mysqli_stmt_bind_param($stmt, "isii", $vendorId, $assessmentName, $assessmentYear, $requestedBy);
                }
                mysqli_stmt_execute($stmt);

                $assessmentId = mysqli_insert_id($db);

                // Apply assessment-level implementation team to cloned risk items (owner encoding).
                $applyTeamToClone = $implementationTeamId > 0 ? (int) $implementationTeamId : 0;

                if ($templateTableId > 0) {
                    $u = @mysqli_prepare($db, 'UPDATE vendor_risk_assessments SET risk_template_table_id = ? WHERE id = ?');
                    if ($u) {
                        mysqli_stmt_bind_param($u, 'ii', $templateTableId, $assessmentId);
                        mysqli_stmt_execute($u);
                    }
                    $applied = apply_template_table_to_assessment($db, $templateTableId, $assessmentId, $vendorId, $applyTeamToClone);
                    if (empty($applied['success'])) {
                        throw new Exception($applied['message'] ?? 'Failed to apply template set');
                    }
                    $clonedCount = (int)($applied['count'] ?? 0);
                } else {
                    $clonedCount = 0;
                }

                mysqli_commit($db);

                log_audit_event($currentUserId, 'vrm_assessment_create', 'vrm_assessment', $assessmentId, null, [
                    'vendor_id' => $vendorId,
                    'assessment_name' => $assessmentName,
                    'assessment_year' => $assessmentYear,
                    'additional_stakeholder_user_id' => $additionalStakeholderUserId,
                    'implementation_team_id' => $implementationTeamId,
                    'status' => 'Draft',
                ]);

                echo json_encode([
                    'success' => true,
                    'operation' => 'create',
                    'message' => 'Assessment created successfully',
                    'assessment_id' => $assessmentId,
                    'cloned_count' => $clonedCount,
                    /* Phase 6 — acceptance / audit helpers */
                    'template_table_id' => $templateTableId > 0 ? $templateTableId : null,
                    'risk_clone_mode' => $templateTableId > 0 ? 'template_set' : 'none',
                    'risk_snapshot' => true,
                ]);

            } catch (Exception $e) {
                // Rollback transaction
                mysqli_rollback($db);
                echo json_encode(['success' => false, 'message' => 'Failed to create assessment: ' . $e->getMessage()]);
            }
            break;

        case 'update':
            $assessmentId = (int)$_POST['assessment_id'];
            $assessment = vrm_require_assessment_access($db, $currentUserId, $assessmentId, 'edit');
            $assessmentName = $_POST['assessment_name'] ?? '';
            $assessmentYear = (int)$_POST['assessment_year'];
            $additionalStakeholderUserId = vrm_parse_additional_stakeholder_user_id($db);
            $implementationTeamId = (int) ($_POST['implementation_team_id'] ?? 0);

            if (empty($assessmentName) || empty($assessmentYear)) {
                echo json_encode(['success' => false, 'message' => 'Required fields are missing']);
                break;
            }
            if ($additionalStakeholderUserId === null) {
                echo json_encode(['success' => false, 'message' => 'Additional stakeholder is required']);
                break;
            }
            if ($additionalStakeholderUserId === -1) {
                echo json_encode(['success' => false, 'message' => 'Additional stakeholder is invalid']);
                break;
            }

            $old = [
                'assessment_name' => $assessment['assessment_name'] ?? '',
                'assessment_year' => $assessment['assessment_year'] ?? '',
                'additional_stakeholder_user_id' => $assessment['additional_stakeholder_user_id'] ?? null,
                'implementation_team_id' => $assessment['implementation_team_id'] ?? null,
            ];

            if (vrm_table_has_column($db, 'vendor_risk_assessments', 'additional_stakeholder_user_id')) {
                $query = "UPDATE vendor_risk_assessments 
                         SET assessment_name = ?, assessment_year = ?, additional_stakeholder_user_id = ?, implementation_team_id = ?
                         WHERE id = ?";
                $stmt = mysqli_prepare($db, $query);
                mysqli_stmt_bind_param($stmt, "siiii", $assessmentName, $assessmentYear, $additionalStakeholderUserId, $implementationTeamId, $assessmentId);
            } else {
                $query = "UPDATE vendor_risk_assessments 
                         SET assessment_name = ?, assessment_year = ?
                         WHERE id = ?";
                $stmt = mysqli_prepare($db, $query);
                mysqli_stmt_bind_param($stmt, "sii", $assessmentName, $assessmentYear, $assessmentId);
            }

            if (mysqli_stmt_execute($stmt)) {
                log_audit_event($currentUserId, 'vrm_assessment_edit', 'vrm_assessment', $assessmentId, $old, [
                    'assessment_name' => $assessmentName,
                    'assessment_year' => $assessmentYear,
                    'additional_stakeholder_user_id' => $additionalStakeholderUserId,
                    'implementation_team_id' => $implementationTeamId,
                ]);
                echo json_encode(['success' => true, 'operation' => 'update', 'message' => 'Assessment updated successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to update assessment']);
            }
            break;

        case 'submit':
            $assessmentId = (int)$_POST['id'];
            $assessment = vrm_require_assessment_access($db, $currentUserId, $assessmentId, 'submit');
            $chk = vrm_assessment_all_risk_items_complete_for_submit($db, $assessmentId);
            if (!$chk['ok']) {
                echo json_encode(['success' => false, 'message' => $chk['message'] ?? 'Risk items are incomplete']);
                break;
            }

            $old_status = $assessment['status'] ?? 'Draft';
            if (vrm_mark_assessment_submitted($db, $assessmentId, $currentUserId)) {
                log_audit_event($currentUserId, 'vrm_assessment_submit', 'vrm_assessment', $assessmentId, ['status' => $old_status], ['status' => 'Pending_Approval']);
                $chain = vrm_get_approval_chain($assessment);
                $next_step = $chain[0] ?? null;
                if (is_array($next_step)) {
                    $role = (string) ($next_step['role_required'] ?? '');
                    $approver_ids = vrm_get_role_holder_user_ids_for_assessment_teams($db, $assessment, $role);
                    $explicit_approver_id = (int) ($next_step['user_id'] ?? 0);
                    if ($explicit_approver_id > 0) {
                        $approver_ids[] = $explicit_approver_id;
                    }
                    $approver_ids = array_values(array_unique(array_map('intval', $approver_ids)));
                    foreach ($approver_ids as $approver_id) {
                        if ($approver_id === $currentUserId) {
                            continue;
                        }
                        create_notification(
                            $approver_id,
                            'vrm_signing',
                            'VRM assessment awaiting approval',
                            sprintf(
                                'VRM assessment %d (%s) is ready for your approval.',
                                $assessmentId,
                                trim((string) ($assessment['assessment_name'] ?? ''))
                            ),
                            '/vrm/risk_assessment.php?id=' . $assessmentId,
                            'high'
                        );
                    }
                }
                echo json_encode(['success' => true, 'operation' => 'submit', 'message' => 'Assessment submitted successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Assessment cannot be submitted or not found']);
            }
            break;

        case 'get_risk_items':
            $assessmentId = (int)$_POST['assessment_id'];
            vrm_require_assessment_access($db, $currentUserId, $assessmentId, 'view');
            vrm_ensure_assessment_risk_codes($db, $assessmentId);
            $riskItems = [];
            $query = "SELECT ri.*, rt.category as template_category
                     FROM vendor_risk_items ri
                     LEFT JOIN vendor_risk_templates rt ON ri.template_risk_id = rt.id
                     WHERE ri.assessment_id = ?
                     ORDER BY rt.category, ri.title";
            $stmt = mysqli_prepare($db, $query);
            mysqli_stmt_bind_param($stmt, "i", $assessmentId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);

            while ($row = mysqli_fetch_assoc($result)) {
                vrm_augment_vendor_risk_item_row_scores($row);
                $row['risk_code_display'] = vrm_risk_item_display_id($row);
                $riskItems[] = $row;
            }

            echo json_encode(['success' => true, 'operation' => 'get_risk_items', 'data' => $riskItems]);
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
            break;
    }

    mysqli_close($db);
?>
