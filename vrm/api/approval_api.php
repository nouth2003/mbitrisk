<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_audit.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_approval_engine.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_assessment_approval.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_assessment_export.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_risk_code.php'));
    require_once(realpath(__DIR__ . '/../../includes/notifications.php'));

    if (!function_exists('vrm_export_table_has_column')) {
        /** Detect optional columns for backward-compatible exports. */
        function vrm_export_table_has_column(mysqli $db, string $table, string $column): bool
        {
            static $cache = [];
            $key = $table . '.' . $column;
            if (array_key_exists($key, $cache)) {
                return $cache[$key];
            }
            $t = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
            $c = mysqli_real_escape_string($db, $column);
            $q = mysqli_query($db, "SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
            $cache[$key] = ($q && mysqli_num_rows($q) > 0);

            return $cache[$key];
        }
    }

    if (!function_exists('vrm_export_first_text')) {
        /**
         * Pick first meaningful scalar (trimmed non-empty); JSON-encode non-scalars.
         */
        function vrm_export_first_text(mixed ...$candidates): string
        {
            foreach ($candidates as $c) {
                if ($c === null) {
                    continue;
                }
                if (!is_scalar($c)) {
                    return (string) json_encode($c, JSON_UNESCAPED_UNICODE);
                }
                $s = trim((string) $c);
                if ($s !== '') {
                    return $s;
                }
            }

            return '';
        }
    }

    if (!function_exists('vrm_export_bootstrap_language')) {
        /** Load session/default language for export labels (API may have bound default lang pre-session). */
        function vrm_export_bootstrap_language(): void
        {
            if (function_exists('simplerisk_reload_language')) {
                simplerisk_reload_language();
            }
            require_once realpath(__DIR__ . '/../includes/vrm_lang.php');
        }
    }

    if (!function_exists('vrm_export_assessment_column_label')) {
        function vrm_export_assessment_column_label(string $columnKey): string
        {
            static $map = [
                'risk_code' => ['RiskID', 'Risk ID'],
                'title' => ['Subject', 'Risk subject'],
                'description' => ['Description', 'Description'],
                'current_control_measure' => ['VrmCurrentControlMeasures', 'Current control measures'],
                'inherent_risk_score' => ['VrmInherentRiskShort', 'Inherent risk'],
                'additional_control_measure' => ['VrmAdditionalMitigationMeasures', 'Additional mitigation measures'],
                'implementation_team' => ['VrmImplementationTeam', 'Implementation responsibility (team)'],
                'residual_risk_score' => ['VrmResidualRiskShort', 'Residual risk'],
            ];
            $pair = $map[$columnKey] ?? [$columnKey, $columnKey];

            return vrm_lang($pair[0], $pair[1]);
        }
    }

    if (!function_exists('vrm_export_risk_item_cell_string')) {
        /**
         * Excel column names vs DB: control / mitigation / *_measure; template join supplies tmpl_* fallbacks.
         * Uses first non-empty text so empty DB columns do not block fallbacks (common after template clone).
         */
        function vrm_export_risk_item_cell_string(array $row, string $exportColumn): string
        {
            $v = null;
            switch ($exportColumn) {
                case 'current_control_measure':
                    return vrm_export_first_text(
                        $row['current_control_measure'] ?? null,
                        $row['control'] ?? null,
                        $row['tmpl_ccm'] ?? null
                    );
                case 'additional_control_measure':
                    return vrm_export_first_text(
                        $row['additional_control_measure'] ?? null,
                        $row['mitigation'] ?? null,
                        $row['tmpl_acm'] ?? null
                    );
                case 'implementation_team':
                    $fromOwner = '';
                    $ownerRaw = (string) ($row['owner'] ?? '');
                    if ($ownerRaw !== '') {
                        if (preg_match('/^\s*Team:\s*(.+?)(?=\s*\|\s*ETA:|$)/us', $ownerRaw, $m)) {
                            $fromOwner = trim($m[1]);
                        } elseif (preg_match('/\|\s*Team:\s*([^|]+?)(?=\s*\|\s*ETA:|$)/u', $ownerRaw, $m)) {
                            $fromOwner = trim($m[1]);
                        }
                    }

                    return vrm_export_first_text(
                        $row['implementation_team_name'] ?? null,
                        $row['item_team_name'] ?? null,
                        $row['tmpl_implementation_team_name'] ?? null,
                        $fromOwner !== '' ? $fromOwner : null
                    );
                case 'inherent_risk_score':
                    if (!function_exists('vrm_score25_to_five_level_label')) {
                        require_once realpath(__DIR__ . '/../includes/vrm_risk_score.php');
                    }

                    return vrm_score25_to_five_level_label($row['inherent_risk_score'] ?? 0);
                case 'residual_risk_score':
                    if (!function_exists('vrm_score25_to_five_level_label')) {
                        require_once realpath(__DIR__ . '/../includes/vrm_risk_score.php');
                    }

                    return vrm_score25_to_five_level_label($row['residual_risk_score'] ?? 0);
                case 'template_risk_id':
                    $v = $row['template_risk_id'] ?? $row['risk_template_id'] ?? '';
                    break;
                case 'id':
                case 'risk_code':
                    $v = vrm_risk_item_display_id($row);
                    break;
                default:
                    $v = $row[$exportColumn] ?? '';
            }

            if ($v === null) {
                return '';
            }
            if (is_bool($v)) {
                return $v ? '1' : '0';
            }
            if (!is_scalar($v)) {
                return (string) json_encode($v, JSON_UNESCAPED_UNICODE);
            }

            return (string) $v;
        }
    }

    $ctx = vrm_api_json_bootstrap('view');
    $db = $ctx['db'];
    $action = $ctx['action'];
    $currentUserId = (int)$ctx['user_id'];
    $vrmVisSql = vrm_sql_assessment_visibility($db, $currentUserId, 'a');
    $vrmVisSuffix = $vrmVisSql !== null ? ' AND ' . $vrmVisSql : '';

    if (!function_exists('vrm_approval_api_query')) {
        /**
         * @return mysqli_result|bool
         */
        function vrm_approval_api_query(mysqli $db, string $sql, string $context)
        {
            $result = mysqli_query($db, $sql);
            if ($result === false) {
                error_log('[VRM approval_api] ' . $context . ': ' . mysqli_error($db) . ' | SQL: ' . $sql);
            }

            return $result;
        }
    }

    if (!function_exists('vrm_approval_api_enrich_list_row')) {
        /**
         * @param array<string, mixed> $row
         * @return array<string, mixed>
         */
        function vrm_approval_api_enrich_list_row(mysqli $db, array $row, int $userId): array
        {
            $row = vrm_enrich_assessment_list_approval_fields($db, $row);
            $row['assessment_display_id'] = vrm_assessment_display_id($row);

            return vrm_enrich_assessment_signed_document_fields($row, $userId);
        }
    }

    switch ($action) {
        case 'list_pending':
            $assessments = [];
            $frag = vrm_assessment_approval_sql_fragments($db);
            $query = vrm_assessment_list_select_sql($db) . "
                     WHERE {$frag['pending_predicate']}{$vrmVisSuffix}
                     " . vrm_assessment_list_order_by_sql($db);
            $result = vrm_approval_api_query($db, $query, 'list_pending');
            if ($result) {
                while ($row = mysqli_fetch_assoc($result)) {
                    $actx = vrm_assessment_load_context($db, $row);
                    if ($actx && rbac_can_view_vrm_assessment($currentUserId, $actx)) {
                        $merged = array_merge($row, $actx);
                        $merged['user_pending_level'] = vrm_user_pending_approval_level($currentUserId, $merged);
                        $merged['can_final_approve'] = function_exists('rbac_can_vrm_review_approval')
                            && rbac_can_vrm_review_approval($currentUserId, $merged)
                            && (string) ($merged['status'] ?? '') === 'PENDING_TEAM_LEADER_APPROVAL';
                        $assessments[] = vrm_approval_api_enrich_list_row($db, $merged, $currentUserId);
                    }
                }
            }

            echo json_encode(['success' => $result !== false, 'data' => $assessments, 'message' => $result === false ? 'Database query failed' : null]);
            break;

        case 'list_pending_reviewer':
            // Assessments where TL has assigned an active Reviewer (awaiting review).
            $assessments = [];
            if (!function_exists('vrm_table_exists') || !vrm_table_exists($db, 'vrm_assessment_assignments')) {
                echo json_encode(['success' => true, 'data' => []]);
                break;
            }
            $query = vrm_assessment_list_select_sql($db) . "
                     INNER JOIN vrm_assessment_assignments rev
                             ON rev.assessment_id = a.id
                            AND rev.assigned_role = 'REVIEWER'
                            AND rev.status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
                     WHERE a.status IN ('Assigned','ASSIGNED_TO_TEAM_LEADER','IN_REVIEW','REVIEW_IN_PROGRESS','Under_Review')
                     {$vrmVisSuffix}
                     " . vrm_assessment_list_order_by_sql($db);
            $result = vrm_approval_api_query($db, $query, 'list_pending_reviewer');
            $seen = [];
            if ($result) {
                while ($row = mysqli_fetch_assoc($result)) {
                    $aid = (int) ($row['id'] ?? 0);
                    if ($aid <= 0 || isset($seen[$aid])) {
                        continue;
                    }
                    $seen[$aid] = true;
                    $actx = vrm_assessment_load_context($db, $row);
                    if ($actx && rbac_can_view_vrm_assessment($currentUserId, $actx)) {
                        $enriched = vrm_enrich_pending_reviewer_list_row(
                            $db,
                            vrm_approval_api_enrich_list_row($db, array_merge($row, $actx), $currentUserId)
                        );
                        $enriched['is_assigned_reviewer'] = ((int) ($enriched['reviewer_user_id'] ?? 0) === $currentUserId);
                        $assessments[] = $enriched;
                    }
                }
            }

            echo json_encode([
                'success' => $result !== false,
                'data' => $assessments,
                'message' => $result === false ? 'Database query failed' : null,
            ]);
            break;

        case 'list_reviewed':
            // Review complete (legacy Review_Completed) — not yet pending approval / approved.
            $assessments = [];
            $query = vrm_assessment_list_select_sql($db) . "
                     WHERE a.status = 'Review_Completed'{$vrmVisSuffix}
                     " . vrm_assessment_list_order_by_sql($db);
            $result = vrm_approval_api_query($db, $query, 'list_reviewed');
            if ($result) {
                while ($row = mysqli_fetch_assoc($result)) {
                    $actx = vrm_assessment_load_context($db, $row);
                    if ($actx && rbac_can_view_vrm_assessment($currentUserId, $actx)) {
                        $assessments[] = vrm_approval_api_enrich_list_row($db, array_merge($row, $actx), $currentUserId);
                    }
                }
            }

            echo json_encode([
                'success' => $result !== false,
                'data' => $assessments,
                'message' => $result === false ? 'Database query failed' : null,
            ]);
            break;

        case 'list_approved':
            $assessments = [];
            $query = vrm_assessment_list_select_sql($db) . "
                     WHERE a.status IN ('Approved','FINAL_APPROVED','Signed'){$vrmVisSuffix}
                     " . vrm_assessment_list_order_by_sql($db);
            $result = vrm_approval_api_query($db, $query, 'list_approved');
            if ($result) {
                while ($row = mysqli_fetch_assoc($result)) {
                    $actx = vrm_assessment_load_context($db, $row);
                    if ($actx && rbac_can_view_vrm_assessment($currentUserId, $actx)) {
                        $assessments[] = vrm_approval_api_enrich_list_row($db, array_merge($row, $actx), $currentUserId);
                    }
                }
            }

            echo json_encode(['success' => $result !== false, 'data' => $assessments]);
            break;

        case 'list_rejected':
            $assessments = [];
            $rejectedByExpr = vrm_table_exists($db, 'vrm_approval_history')
                ? "(SELECT u.name FROM vrm_approval_history h
                    INNER JOIN `user` u ON u.value = h.approver_id
                    WHERE h.assessment_id = a.id AND h.decision = 'rejected'
                    ORDER BY h.decided_at DESC, h.id DESC LIMIT 1) AS rejected_by_name"
                : 'NULL AS rejected_by_name';
            $query = str_replace(
                ' AS approval_date',
                ' AS approval_date, ' . $rejectedByExpr,
                vrm_assessment_list_select_sql($db)
            ) . "
                     WHERE a.status = 'Rejected'{$vrmVisSuffix}
                     " . vrm_assessment_list_order_by_sql($db);
            $result = vrm_approval_api_query($db, $query, 'list_rejected');
            if ($result) {
                while ($row = mysqli_fetch_assoc($result)) {
                    $actx = vrm_assessment_load_context($db, $row);
                    if ($actx && rbac_can_view_vrm_assessment($currentUserId, $actx)) {
                        $row['assessment_display_id'] = vrm_assessment_display_id($row);
                        $assessments[] = $row;
                    }
                }
            }

            echo json_encode(['success' => $result !== false, 'data' => $assessments]);
            break;

        case 'list_all':
            $assessments = [];
            $query = vrm_assessment_list_select_sql($db) . "
                     WHERE 1=1{$vrmVisSuffix}
                     " . vrm_assessment_list_order_by_sql($db);
            $result = vrm_approval_api_query($db, $query, 'list_all');
            if ($result) {
                while ($row = mysqli_fetch_assoc($result)) {
                    $actx = vrm_assessment_load_context($db, $row);
                    if ($actx && rbac_can_view_vrm_assessment($currentUserId, $actx)) {
                        $assessments[] = vrm_approval_api_enrich_list_row($db, array_merge($row, $actx), $currentUserId);
                    }
                }
            }

            echo json_encode(['success' => $result !== false, 'data' => $assessments]);
            break;

        case 'get_assessment':
            $assessmentId = vrm_sanitize_int($_POST['id'] ?? 0, 1);
            vrm_require_view_assessment($db, $currentUserId, $assessmentId, 'get_assessment');
            $query = vrm_assessment_list_select_sql($db) . ' WHERE a.id = ?';
            $stmt = mysqli_prepare($db, $query);
            mysqli_stmt_bind_param($stmt, "i", $assessmentId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            
            if ($assessment = mysqli_fetch_assoc($result)) {
                echo json_encode(['success' => true, 'assessment' => $assessment]);
            } else {
                vrm_rbac_deny_json('Assessment not found', 404);
            }
            break;

        case 'process_approval':
            vrm_verify_csrf();
            vrm_rate_limit_approval($currentUserId);
            $assessmentId = (int)($_POST['assessment_id'] ?? 0);
            $approvalLevelRaw = $_POST['approval_level'] ?? '';
            $approvalAction = $_POST['approval_action'] ?? '';
            $comments = $_POST['comments'] ?? '';
            $rejectionReason = $_POST['rejection_reason'] ?? '';

            if ($assessmentId <= 0 || $approvalAction === '') {
                echo json_encode(['success' => false, 'message' => 'Required fields are missing']);
                break;
            }

            $assessment = vrm_require_view_assessment($db, $currentUserId, $assessmentId, 'process_approval');
            if (!function_exists('vrm_seed_approval_steps')) {
                require_once(realpath(__DIR__ . '/../includes/vrm_approval_steps.php'));
            }
            vrm_seed_approval_steps($db, $assessmentId, $assessment);
            $chain = vrm_get_approval_chain($assessment);
            $pending = vrm_get_pending_approval_step($db, $assessmentId);
            $level = vrm_resolve_approval_level($approvalLevelRaw, $chain);
            if ($level <= 0 && $pending !== null) {
                $level = (int) ($pending['step_order'] ?? 0);
            }
            if ($level <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid approval level']);
                break;
            }
            if ($pending !== null && $level !== (int) ($pending['step_order'] ?? 0)) {
                echo json_encode(['success' => false, 'message' => 'Approval level is not the current pending step']);
                break;
            }

            $is_reject = ($approvalAction === 'reject');
            if ($is_reject) {
                if (!rbac_can_reject_vrm($currentUserId, $assessment, $level)) {
                    vrm_rbac_deny_json('You are not authorized to reject at this level.');
                }
                if (trim((string)$rejectionReason) === '') {
                    echo json_encode(['success' => false, 'message' => 'Rejection reason is required']);
                    break;
                }
            } elseif ($approvalAction === 'approve') {
                if (!rbac_can_approve_vrm($currentUserId, $assessment, $level)) {
                    vrm_rbac_deny_json('You are not authorized to approve at this level.');
                }
            } else {
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                break;
            }

            $old_snapshot = [
                'status' => $assessment['status'] ?? '',
                'team_lead_approved_by' => vrm_assessment_team_lead_approved_by_id($assessment) ?: null,
            ];

            mysqli_begin_transaction($db);

            try {
                $role = $pending !== null
                    ? (string) ($pending['approver_role'] ?? 'TEAM_LEAD')
                    : 'TEAM_LEAD';
                $comment = $is_reject ? (string) $rejectionReason : (string) $comments;
                $decision = vrm_apply_approval_step_decision(
                    $db,
                    $assessmentId,
                    $currentUserId,
                    $is_reject,
                    $comment !== '' ? $comment : null
                );
                if (empty($decision['success'])) {
                    throw new Exception((string) ($decision['error'] ?? 'Failed to update assessment approval state'));
                }
                $new_status = (string) ($decision['new_status'] ?? ($is_reject ? 'Rejected' : 'Approved'));
                vrm_record_approval_history(
                    $db,
                    $assessmentId,
                    $level,
                    $currentUserId,
                    $is_reject ? 'rejected' : 'approved',
                    $role,
                    $comment !== '' ? $comment : null
                );
                $message = $is_reject
                    ? 'Assessment rejected successfully'
                    : ($new_status === 'Approved'
                        ? 'Assessment approved successfully'
                        : 'Approval step recorded; awaiting next approver');

                mysqli_commit($db);

                if (!function_exists('notification_mark_actioned_for_reference')) {
                    $notif = realpath(__DIR__ . '/../../includes/notifications.php');
                    if ($notif && is_readable($notif)) {
                        require_once $notif;
                    }
                }
                if (function_exists('notification_mark_actioned_for_reference')
                    && ($is_reject || in_array(($new_status ?? ''), ['Approved', 'FINAL_APPROVED', 'Rejected'], true))
                ) {
                    notification_mark_actioned_for_reference('vrm', $assessmentId, $currentUserId);
                }

                if (!$is_reject && in_array(($new_status ?? ''), ['Approved', 'FINAL_APPROVED'], true)) {
                    if (!function_exists('vrm_version_on_approved')) {
                        require_once(realpath(__DIR__ . '/../includes/vrm_assessment_versioning.php'));
                    }
                    vrm_version_on_approved($db, $assessmentId, $currentUserId);
                }

                if (!$is_reject && in_array(($new_status ?? ''), ['Pending_Approval', 'Submitted'], true)) {
                    $next_step = null;
                    foreach ($chain as $step) {
                        if ((int) ($step['level'] ?? 0) > $level) {
                            $next_step = $step;
                            break;
                        }
                    }
                    if (is_array($next_step)) {
                        $next_role = (string) ($next_step['role_required'] ?? '');
                        $next_approver_ids = vrm_get_role_holder_user_ids_for_assessment_teams($db, $assessment, $next_role);
                        $explicit_approver_id = (int) ($next_step['user_id'] ?? 0);
                        if ($explicit_approver_id > 0) {
                            $next_approver_ids[] = $explicit_approver_id;
                        }
                        foreach (array_values(array_unique(array_map('intval', $next_approver_ids))) as $next_approver_id) {
                            if ($next_approver_id === $currentUserId) {
                                continue;
                            }
                            create_notification(
                                $next_approver_id,
                                'vrm_signing',
                                'VRM approval step ready',
                                sprintf('VRM assessment %d is ready for your approval.', $assessmentId),
                                '/vrm/risk_assessment.php?id=' . $assessmentId,
                                'high'
                            );
                        }
                    }
                }

                $submitter_id = (int) ($assessment['submitted_by'] ?? 0);
                if ($submitter_id <= 0) {
                    $submitter_id = (int) ($assessment['requested_by'] ?? 0);
                }
                if ($submitter_id > 0 && $submitter_id !== $currentUserId) {
                    create_notification(
                        $submitter_id,
                        'vrm_approval',
                        $is_reject ? 'VRM assessment rejected' : 'VRM assessment approved',
                        sprintf(
                            'VRM assessment %d was %s.',
                            $assessmentId,
                            $is_reject ? 'rejected' : 'approved'
                        ),
                        '/vrm/risk_assessment.php?id=' . $assessmentId,
                        $is_reject ? 'high' : 'normal'
                    );
                }

                log_audit_event(
                    $currentUserId,
                    $is_reject ? 'vrm_assessment_reject' : 'vrm_assessment_approve',
                    'vrm_assessment',
                    $assessmentId,
                    $old_snapshot,
                    ['status' => $new_status ?? 'Rejected', 'level' => $level, 'comment' => $comments]
                );

                echo json_encode(['success' => true, 'message' => $message, 'status' => $new_status ?? 'Rejected']);

            } catch (Exception $e) {
                mysqli_rollback($db);
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'get_approval_chain':
            $assessmentId = (int)($_POST['assessment_id'] ?? $_GET['assessment_id'] ?? 0);
            $assessment = vrm_require_view_assessment($db, $currentUserId, $assessmentId, 'get_approval_chain');
            $payload = vrm_approval_chain_ui_payload($currentUserId, $assessment, $db);
            $payload['success'] = true;
            $payload['risk_level'] = $assessment['risk_level_band'] ?? 'low';
            echo json_encode($payload);
            break;

        case 'get_approval_status':
            $assessmentId = vrm_sanitize_int($_POST['assessment_id'] ?? $_GET['assessment_id'] ?? 0, 1);
            vrm_require_view_assessment($db, $currentUserId, $assessmentId, 'get_approval_status');
            if (vrm_assessment_approval_schema_v2($db)) {
                $query = "SELECT status, submitted_at, submitted_by, team_lead_approved_at, team_lead_approved_by,
                         subu.name AS submitted_by_name, tla.name AS team_lead_name
                         FROM vendor_risk_assessments a
                         LEFT JOIN `user` subu ON subu.value = a.submitted_by
                         LEFT JOIN `user` tla ON tla.value = a.team_lead_approved_by
                         WHERE a.id = ?";
            } else {
                $query = "SELECT status, requested_by, approved_by_team_lead, approval_date,
                         u.name AS submitted_by_name, tl.name AS team_lead_name
                         FROM vendor_risk_assessments a
                         LEFT JOIN `user` u ON u.value = a.requested_by
                         LEFT JOIN `user` tl ON tl.value = a.approved_by_team_lead
                         WHERE a.id = ?";
            }
            $stmt = mysqli_prepare($db, $query);
            mysqli_stmt_bind_param($stmt, "i", $assessmentId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            
            if ($status = mysqli_fetch_assoc($result)) {
                echo json_encode(['success' => true, 'status' => $status]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Assessment not found']);
            }
            break;

        case 'export_assessment':
            $req = array_merge($_GET, $_POST);
            $assessmentId = (int) ($req['assessment_id'] ?? $req['id'] ?? 0);
            if ($assessmentId <= 0) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => 'Invalid assessment id']);
                mysqli_close($db);
                exit;
            }

            $assessment = vrm_require_view_assessment($db, $currentUserId, $assessmentId, 'export_assessment');

            $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
            if ($autoload === false || !is_file($autoload)) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'message' => 'Export library not available']);
                mysqli_close($db);
                exit;
            }
            require_once $autoload;
            require_once realpath(__DIR__ . '/../includes/vrm_risk_score.php');
            vrm_export_bootstrap_language();

            $exportData = vrm_export_assessment_data($db, $assessmentId);
            $exportLoadError = $exportData['load_error'];

            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $spreadsheet->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle(vrm_lang('Risks', 'Risks'));

            $exportColumns = $exportData['columns'];

            $col = 1;
            foreach ($exportColumns as $h) {
                $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . '1';
                $sheet->setCellValue($cell, vrm_export_assessment_column_label($h));
                $col++;
            }

            if ($exportData['rows'] !== []) {
                foreach ($exportData['rows'] as $i => $row) {
                    $dataRow = $i + 2;
                    $col = 1;
                    foreach ($exportColumns as $h) {
                        $val = $row[$h];
                        $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . (string) $dataRow;
                        $sheet->setCellValue($cell, $val);
                        $col++;
                    }
                }
            } else {
                $msg = $exportLoadError !== ''
                    ? sprintf(
                        vrm_lang('VrmExportCouldNotLoadRisks', 'Could not load risk rows: %s'),
                        $exportLoadError
                    )
                    : vrm_lang('VrmExportNoRiskItems', 'No risk items for this assessment.');
                $sheet->setCellValue('A2', $msg);
            }

            $maxCol = count($exportColumns);
            for ($c = 1; $c <= $maxCol; $c++) {
                $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
            }

            $filename = 'assessment_' . $assessmentId . '_risks.xlsx';
            if (!headers_sent()) {
                header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                header('Cache-Control: max-age=0');
                header('Pragma: public');
            }

            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save('php://output');
            mysqli_close($db);
            exit;

        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
            break;
    }

    // Close database connection
    mysqli_close($db);
?>
