<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required files
require_once(realpath(__DIR__ . '/functions.php'));
if (!function_exists('get_risk_scope_filter')) {
    require_once(realpath(__DIR__ . '/permissions.php'));
}
require_once(realpath(__DIR__ . '/api_rbac.php'));
require_once(realpath(__DIR__ . '/review_cycle_retention.php'));

/***********************************************
 * FUNCTION: GET CURRENT CYCLE USER INFO       *
 * Resolves session user or falls back to      *
 * first valid DB user (FK-safe)               *
 ***********************************************/
function get_cycle_user_info() {
    $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    $username = isset($_SESSION['user']) ? $_SESSION['user'] : 'Unknown';
    $role = isset($_SESSION['role']) ? $_SESSION['role'] : 'Unknown';

    // Validate user_id exists in user table (FK constraint)
    if ($user_id > 0) {
        $db = db_open();
        $stmt = $db->prepare("SELECT value, username FROM user WHERE value = :uid LIMIT 1");
        $stmt->bindParam(':uid', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);
        if ($row) {
            return ['user_id' => (int)$row['value'], 'username' => $username ?: $row['username'], 'role' => $role];
        }
    }

    // Fallback: get first user from DB
    $db = db_open();
    $stmt = $db->prepare("SELECT value, username FROM user ORDER BY value ASC LIMIT 1");
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    if ($row) {
        return ['user_id' => (int)$row['value'], 'username' => $row['username'], 'role' => 'Unknown'];
    }
    return ['user_id' => 0, 'username' => 'System', 'role' => 'Unknown'];
}

/***********************************************
 * VALID STATUS TRANSITIONS                    *
 ***********************************************/
function get_valid_cycle_transitions() {
    return [
        'Draft'             => ['Submitted'],
        'Submitted'         => ['Submitted'],  // kept for backward compat; actual target is Level1 Reviewing
        'Level1 Reviewing'  => ['Waiting Level2', 'Rejected'],
        'Waiting Level2'    => ['Approved', 'Rejected'],
        'Approved'          => [], // Locked — no revert without admin override
        'Rejected'          => ['Draft'],
    ];
}

/***********************************************
 * FUNCTION: VALIDATE CYCLE STATUS TRANSITION  *
 ***********************************************/
function is_valid_cycle_transition($from, $to, $admin_override = false) {
    if ($admin_override && $from === 'Approved' && $to === 'Draft') {
        return true; // Admin override to unlock
    }
    // Special case: Submit from Draft actually goes to Level1 Reviewing
    if ($from === 'Draft' && $to === 'Submitted') {
        return true;
    }
    $transitions = get_valid_cycle_transitions();
    return isset($transitions[$from]) && in_array($to, $transitions[$from]);
}

/***********************************************
 * FUNCTION: CREATE REVIEW CYCLE               *
 ***********************************************/
function create_review_cycle($cycle_name, $center_id, $center_name, $year, $framework_ids = []) {
    $user_id = (int) ($_SESSION['uid'] ?? 0);
    if (!function_exists('rbac_sidebar_is_system_admin')) {
        require_once(realpath(__DIR__ . '/sidebar_visibility.php'));
    }
    if (function_exists('is_risk_supervisor_role') && is_risk_supervisor_role($user_id)) {
        return ['success' => false, 'message' => 'Risk Supervisors have read-only access to review cycles.'];
    }
    if (!rbac_sidebar_is_system_admin($user_id) && !api_rbac_can('review_cycle_create')) {
        return ['success' => false, 'message' => 'You do not have permission to create review cycles.'];
    }

    $db = db_open();

    $uinfo = get_cycle_user_info();
    $user_id = $uinfo['user_id'];
    $username = $uinfo['username'];
    $role = $uinfo['role'];

    // Resolve center_name from lookup table if center_id is provided
    if ($center_id > 0 && $center_name === '') {
        $center_name = get_center_name_by_id($center_id);
    }

    // Check uniqueness: one active cycle per center per year (non-Rejected)
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM risk_review_cycles 
        WHERE center_id = :center_id AND year = :year AND status NOT IN ('Rejected')
    ");
    $stmt->bindParam(':center_id', $center_id, PDO::PARAM_INT);
    $stmt->bindParam(':year', $year, PDO::PARAM_INT);
    $stmt->execute();
    if ((int)$stmt->fetchColumn() > 0) {
        db_close($db);
        return ['success' => false, 'message' => 'An active review cycle already exists for this center and year.'];
    }

    $stmt = $db->prepare("
        INSERT INTO risk_review_cycles 
            (cycle_name, year, center_id, center_name, frameworks, status, 
             created_by_user_id, created_by_username, created_by_role)
        VALUES 
            (:cycle_name, :year, :center_id, :center_name, :frameworks, 'Draft',
             :user_id, :username, :role)
    ");
    // Store framework names as JSON for display/snapshot purposes
    $frameworks_json = '[]';
    if (!empty($framework_ids)) {
        $fw_names = [];
        foreach (get_review_cycle_frameworks() as $fw) {
            if (in_array($fw['value'], $framework_ids)) {
                $fw_names[] = $fw['name'];
            }
        }
        $frameworks_json = json_encode($fw_names, JSON_UNESCAPED_UNICODE);
    }
    $stmt->bindParam(':cycle_name', $cycle_name, PDO::PARAM_STR);
    $stmt->bindParam(':year', $year, PDO::PARAM_INT);
    $stmt->bindParam(':center_id', $center_id, PDO::PARAM_INT);
    $stmt->bindParam(':center_name', $center_name, PDO::PARAM_STR);
    $stmt->bindParam(':frameworks', $frameworks_json, PDO::PARAM_STR);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':username', $username, PDO::PARAM_STR);
    $stmt->bindParam(':role', $role, PDO::PARAM_STR);
    $stmt->execute();

    $cycle_id = (int)$db->lastInsertId();
    db_close($db);

    // Save framework assignments
    if (!empty($framework_ids)) {
        set_cycle_frameworks($cycle_id, $framework_ids);
    }

    // Audit log
    log_review_cycle_event($cycle_id, 'cycle_created', "Review Cycle \"{$cycle_name}\" created for center \"{$center_name}\", year {$year}.");

    return ['success' => true, 'cycle_id' => $cycle_id];
}

/***********************************************
 * FUNCTION: GET REVIEW CYCLE BY ID            *
 ***********************************************/
function get_review_cycle($cycle_id) {
    $db = db_open();
    $stmt = $db->prepare("SELECT * FROM risk_review_cycles WHERE id = :id");
    $stmt->bindParam(':id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $result;
}

/***********************************************
 * FUNCTION: GET PENDING APPROVAL CYCLES       *
 * Returns cycles with status 'Submitted' that *
 * the current user can approve.                *
 ***********************************************/
function get_pending_approval_cycles_for_manager() {
    $current_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    if ($current_user_id === 0) return [];

    $is_admin = rbac_can((int) ($_SESSION['uid'] ?? 0), 'system_admin');

    $db = db_open();

    if ($is_admin) {
        // Admin sees all submitted cycles
        $stmt = $db->prepare("
            SELECT rc.*, u.name AS submitter_name
            FROM risk_review_cycles rc
            LEFT JOIN user u ON rc.created_by_user_id = u.value
            WHERE rc.status = 'Submitted'
            ORDER BY rc.submitted_at DESC
        ");
    } else {
        // Non-admin users see only their own submitted cycles
        $stmt = $db->prepare("
            SELECT rc.*, u.name AS submitter_name
            FROM risk_review_cycles rc
            LEFT JOIN user u ON rc.created_by_user_id = u.value
            WHERE rc.status = 'Submitted'
              AND rc.created_by_user_id = :user_id
            ORDER BY rc.submitted_at DESC
        ");
        $stmt->bindParam(':user_id', $current_user_id, PDO::PARAM_INT);
    }

    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $results;
}

/***********************************************
 * FUNCTION: LIST VISIBILITY FOR REVIEW CYCLES *
 * SQL OR fragments for non-admin list queries   *
 * Returns ['global' => true] or conditions+params
 ***********************************************/
function build_review_cycle_list_visibility($user_id) {
    $user_id = (int)$user_id;
    if ($user_id <= 0) {
        return ['conditions' => ['0=1'], 'params' => []];
    }

    $conditions = [
        'created_by_user_id = :list_creator_id',
        'id IN (SELECT review_cycle_id FROM review_cycle_risk_approvals WHERE reviewer_id = :list_reviewer_id)',
    ];
    $params = [
        ':list_creator_id' => $user_id,
        ':list_reviewer_id' => $user_id,
    ];

    if (!function_exists('get_user_assignments')) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
    }
    if (!function_exists('rbac_scope_is_team_operational_assignment')) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
    }

    $assignments = get_user_assignments($user_id);
    $center_ids = [];
    $team_ids = [];

    foreach ($assignments as $assignment) {
        if ($assignment['role'] === 'GLOBAL_ADMIN' && $assignment['scope_type'] === 'GLOBAL') {
            return ['global' => true];
        }

        if ($assignment['role'] === 'CENTER_DIRECTOR'
            && $assignment['scope_type'] === 'CENTER'
            && !empty($assignment['center_id'])) {
            $center_ids[] = (int)$assignment['center_id'];
        }

        if (rbac_scope_is_team_operational_assignment($assignment)
            && !empty($assignment['team_id'])) {
            $team_ids[] = (int)$assignment['team_id'];
        }
    }

    $center_ids = array_values(array_unique(array_filter($center_ids)));
    $team_ids = array_values(array_unique(array_filter($team_ids)));

    if (!empty($center_ids)) {
        $center_placeholders = [];
        foreach ($center_ids as $index => $center_id) {
            $param_key = ':list_center_' . $index;
            $center_placeholders[] = $param_key;
            $params[$param_key] = $center_id;
        }
        $conditions[] = 'center_id IN (' . implode(', ', $center_placeholders) . ')';
    }

    if (!empty($team_ids)) {
        $team_placeholders = [];
        foreach ($team_ids as $index => $team_id) {
            $param_key = ':list_team_' . $index;
            $team_placeholders[] = $param_key;
            $params[$param_key] = $team_id;
        }
        $conditions[] = 'EXISTS (
            SELECT 1
            FROM review_cycle_risks rcr
            INNER JOIN risks r ON r.id = rcr.risk_id
            WHERE rcr.review_cycle_id = risk_review_cycles.id
              AND r.team_id > 0
              AND r.team_id IN (' . implode(', ', $team_placeholders) . ')
        )';
    }

    return ['conditions' => $conditions, 'params' => $params];
}

/***********************************************
 * FUNCTION: GET ALL REVIEW CYCLES             *
 ***********************************************/
function get_review_cycles($filters = []) {
    $db = db_open();
    $sql = "SELECT * FROM risk_review_cycles WHERE 1=1";
    $params = [];

    $is_admin = rbac_can((int) ($_SESSION['uid'] ?? 0), 'system_admin');
    if (!$is_admin) {
        $current_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
        $visibility = build_review_cycle_list_visibility($current_user_id);

        if (empty($visibility['global'])) {
            $sql .= ' AND (' . implode(' OR ', $visibility['conditions']) . ')';
            $params = array_merge($params, $visibility['params']);
        }
    }

    if (!empty($filters['center_id'])) {
        $sql .= " AND center_id = :center_id";
        $params[':center_id'] = (int)$filters['center_id'];
    }
    if (!empty($filters['year'])) {
        $sql .= " AND year = :year";
        $params[':year'] = (int)$filters['year'];
    }
    if (!empty($filters['status'])) {
        $sql .= " AND status = :status";
        $params[':status'] = $filters['status'];
    }

    $sql .= " ORDER BY year DESC, created_at DESC";
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val);
    }
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $results;
}

/***********************************************
 * FUNCTION: UPDATE REVIEW CYCLE DETAILS       *
 ***********************************************/
function update_review_cycle($cycle_id, $cycle_name, $center_id, $framework_ids = []) {
    $cycle = get_review_cycle($cycle_id);
    if (!$cycle) return ['success' => false, 'message' => 'Cycle not found.'];
    if ($cycle['status'] !== 'Draft') {
        return ['success' => false, 'message' => 'Only Draft cycles can be edited.'];
    }

    // Resolve center_name from lookup table
    $center_name = ($center_id > 0) ? get_center_name_by_id($center_id) : $cycle['center_name'];

    // Build frameworks JSON from selected IDs
    $frameworks_json = '[]';
    if (!empty($framework_ids)) {
        $fw_names = [];
        foreach (get_review_cycle_frameworks() as $fw) {
            if (in_array($fw['value'], $framework_ids)) {
                $fw_names[] = $fw['name'];
            }
        }
        $frameworks_json = json_encode($fw_names, JSON_UNESCAPED_UNICODE);
    }

    $db = db_open();
    $stmt = $db->prepare("
        UPDATE risk_review_cycles 
        SET cycle_name = :cycle_name, center_id = :center_id, center_name = :center_name, frameworks = :frameworks
        WHERE id = :id AND status = 'Draft'
    ");
    $stmt->bindParam(':cycle_name', $cycle_name, PDO::PARAM_STR);
    $stmt->bindParam(':center_id', $center_id, PDO::PARAM_INT);
    $stmt->bindParam(':center_name', $center_name, PDO::PARAM_STR);
    $stmt->bindParam(':frameworks', $frameworks_json, PDO::PARAM_STR);
    $stmt->bindParam(':id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    // Update framework assignments
    set_cycle_frameworks($cycle_id, $framework_ids);

    log_review_cycle_event($cycle_id, 'cycle_updated', "Review Cycle details updated.");
    return ['success' => true];
}

/***********************************************
 * FUNCTION: TRANSITION REVIEW CYCLE STATUS    *
 ***********************************************/
function transition_review_cycle($cycle_id, $new_status, $comment = '', $admin_override = false) {
    $cycle = get_review_cycle($cycle_id);
    if (!$cycle) return ['success' => false, 'message' => 'Cycle not found.'];

    $current_status = $cycle['status'];

    if (!is_valid_cycle_transition($current_status, $new_status, $admin_override)) {
        $msg = "Invalid status transition from \"{$current_status}\" to \"{$new_status}\".";
        log_review_cycle_event($cycle_id, 'transition_blocked', $msg);
        return ['success' => false, 'message' => $msg];
    }

    // Check permission for Approve/Reject actions
    if (in_array($new_status, ['Approved', 'Rejected'])) {
        $transition_uid = (int) ($_SESSION['uid'] ?? 0);
        if (!function_exists('rbac_sidebar_is_system_admin')) {
            require_once(realpath(__DIR__ . '/sidebar_visibility.php'));
        }
        if (!rbac_sidebar_is_system_admin($transition_uid) && !api_rbac_can('review_cycle_approve')) {
            $msg = "You do not have permission to approve or reject review cycles.";
            log_review_cycle_event($cycle_id, 'transition_blocked', $msg);
            return ['success' => false, 'message' => $msg];
        }
    }

    $uinfo = get_cycle_user_info();
    $user_id = $uinfo['user_id'];
    $username = $uinfo['username'];
    $role = $uinfo['role'];
    $now = date('Y-m-d H:i:s');

    $db = db_open();

    // Build update based on target status
    switch ($new_status) {
        case 'Submitted':
            // Validate cycle has at least one risk before submitting
            $risk_count = count_cycle_risks($cycle_id);
            if ($risk_count === 0) {
                db_close($db);
                return ['success' => false, 'message' => 'Cannot submit a cycle with no risks. Please add risks first.'];
            }

            // Pre-flight: validate teams and leaders and center director exist
            $validation = validate_cycle_for_submission($cycle_id);
            if (!$validation['valid']) {
                db_close($db);
                return ['success' => false, 'message' => $validation['message']];
            }

            // Create Level 1 approval records BEFORE changing status
            $approval_result = create_level1_approvals($cycle_id);
            if (!$approval_result['success']) {
                db_close($db);
                return $approval_result;
            }

            // Only update status after approvals created successfully
            $stmt = $db->prepare("
                UPDATE risk_review_cycles 
                SET status = 'Level1 Reviewing', 
                    current_approval_level = 1,
                    submitted_at = :now, 
                    submitted_by = :user_id
                WHERE id = :id
            ");
            $stmt->bindParam(':now', $now, PDO::PARAM_STR);
            $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
            $stmt->bindParam(':id', $cycle_id, PDO::PARAM_INT);
            $stmt->execute();

            break;

        case 'Approved':
            // Validate cycle has at least one risk
            $risk_count = count_cycle_risks($cycle_id);
            if ($risk_count === 0) {
                db_close($db);
                return ['success' => false, 'message' => 'Cannot approve a cycle with no risks.'];
            }

            $stmt = $db->prepare("
                UPDATE risk_review_cycles 
                SET status = 'Approved', 
                    approved_at = :now, 
                    approved_by_user_id = :user_id,
                    approved_by_username = :username,
                    approved_by_role = :role,
                    approval_comment = :comment
                WHERE id = :id
            ");
            $stmt->bindParam(':now', $now, PDO::PARAM_STR);
            $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
            $stmt->bindParam(':username', $username, PDO::PARAM_STR);
            $stmt->bindParam(':role', $role, PDO::PARAM_STR);
            $stmt->bindParam(':comment', $comment, PDO::PARAM_STR);
            $stmt->bindParam(':id', $cycle_id, PDO::PARAM_INT);
            $stmt->execute();

            // Create immutable snapshots
            $snapshot_result = create_cycle_snapshots($cycle_id);
            if (!$snapshot_result['success']) {
                // Rollback status
                $stmt2 = $db->prepare("UPDATE risk_review_cycles SET status = 'Submitted' WHERE id = :id");
                $stmt2->bindParam(':id', $cycle_id, PDO::PARAM_INT);
                $stmt2->execute();
                db_close($db);
                return $snapshot_result;
            }
            break;

        case 'Rejected':
            $stmt = $db->prepare("
                UPDATE risk_review_cycles 
                SET status = 'Rejected', approval_comment = :comment
                WHERE id = :id
            ");
            $stmt->bindParam(':comment', $comment, PDO::PARAM_STR);
            $stmt->bindParam(':id', $cycle_id, PDO::PARAM_INT);
            $stmt->execute();
            break;

        case 'Draft':
            // D2 approved: Approved -> Draft is non-destructive and atomic.
            if ($current_status === 'Approved' && $admin_override) {
                try {
                    $result = rc_retention_revert_to_draft($db, (int) $cycle_id, (int) $user_id, 'admin_override', null, true);
                } catch (Throwable $e) {
                    db_close($db);
                    return ['success' => false, 'message' => $e->getMessage()];
                }
                db_close($db);
                return $result;
            }

            // Only from Rejected (normal path)
            $stmt = $db->prepare("
                UPDATE risk_review_cycles 
                SET status = 'Draft', 
                    submitted_at = NULL, submitted_by = NULL,
                    approved_at = NULL, approved_by_user_id = NULL,
                    approved_by_username = NULL, approved_by_role = NULL,
                    approval_comment = NULL
                WHERE id = :id
            ");
            $stmt->bindParam(':id', $cycle_id, PDO::PARAM_INT);
            $stmt->execute();
            break;
    }

    db_close($db);

    $action = 'cycle_' . strtolower($new_status);
    $desc = "Review Cycle status changed from \"{$current_status}\" to \"{$new_status}\"";
    if ($comment) $desc .= ". Comment: {$comment}";
    $desc .= ". By: {$username}";
    log_review_cycle_event($cycle_id, $action, $desc);

    return ['success' => true, 'message' => "Cycle status changed to {$new_status}."];
}

/*****************************************************
 * FUNCTION: ADD RISK TO REVIEW CYCLE                *
 *****************************************************/
function add_risk_to_cycle($cycle_id, $risk_id) {
    $cycle = get_review_cycle($cycle_id);
    if (!$cycle) return ['success' => false, 'message' => 'Cycle not found.'];
    if ($cycle['status'] !== 'Draft') {
        $msg = "Cannot add risks to a cycle in \"{$cycle['status']}\" status.";
        log_review_cycle_event($cycle_id, 'add_risk_blocked', $msg . " Risk ID: {$risk_id}");
        return ['success' => false, 'message' => $msg];
    }

    // Validate risk exists and is active
    $db = db_open();
    $stmt = $db->prepare("SELECT id, status FROM risks WHERE id = :risk_id");
    $stmt->bindParam(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $risk = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$risk) {
        db_close($db);
        return ['success' => false, 'message' => 'Risk not found.'];
    }

    if (!risk_has_team_assignment($risk_id)) {
        db_close($db);
        $display_risk_id = risk_get_display_id((int) $risk_id);
        return [
            'success' => false,
            'message' => "Risk #{$display_risk_id} has no team assigned. Open the risk in Management and assign a Team before adding it to this review cycle.",
        ];
    }

    $session_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    if ($session_user_id > 0 && !user_can_access_risk_in_scope($session_user_id, $risk_id)) {
        db_close($db);
        return ['success' => false, 'message' => 'You do not have permission to add this risk to a review cycle.'];
    }

    $user_id = get_cycle_user_info()['user_id'];

    $stmt = $db->prepare("
        INSERT IGNORE INTO review_cycle_risks (review_cycle_id, risk_id, added_by)
        VALUES (:cycle_id, :risk_id, :user_id)
    ");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->bindParam(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $inserted = $stmt->rowCount();
    db_close($db);

    if ($inserted > 0) {
        $display_risk_id = risk_get_display_id((int) $risk_id);
        log_review_cycle_event($cycle_id, 'risk_added', "Risk ID {$display_risk_id} added to cycle.");
        return ['success' => true];
    }
    return ['success' => false, 'message' => 'Risk is already in this cycle.'];
}

/*****************************************************
 * FUNCTION: ADD MULTIPLE RISKS TO REVIEW CYCLE      *
 *****************************************************/
function add_risks_to_cycle($cycle_id, $risk_ids) {
    $added = 0;
    $errors = [];
    foreach ($risk_ids as $rid) {
        $result = add_risk_to_cycle($cycle_id, (int)$rid);
        if ($result['success']) {
            $added++;
        } else {
            $errors[] = "Risk {$rid}: " . $result['message'];
        }
    }
    return ['success' => true, 'added' => $added, 'errors' => $errors];
}

/*****************************************************
 * FUNCTION: REMOVE RISK FROM REVIEW CYCLE           *
 *****************************************************/
function remove_risk_from_cycle($cycle_id, $risk_id) {
    $cycle = get_review_cycle($cycle_id);
    if (!$cycle) return ['success' => false, 'message' => 'Cycle not found.'];
    if ($cycle['status'] !== 'Draft') {
        $msg = "Cannot remove risks from a cycle in \"{$cycle['status']}\" status.";
        log_review_cycle_event($cycle_id, 'remove_risk_blocked', $msg . " Risk ID: {$risk_id}");
        return ['success' => false, 'message' => $msg];
    }

    $db = db_open();
    $stmt = $db->prepare("DELETE FROM review_cycle_risks WHERE review_cycle_id = :cycle_id AND risk_id = :risk_id");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->bindParam(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $deleted = $stmt->rowCount();
    db_close($db);

    if ($deleted > 0) {
        $display_risk_id = risk_get_display_id((int) $risk_id);
        log_review_cycle_event($cycle_id, 'risk_removed', "Risk ID {$display_risk_id} removed from cycle.");
        return ['success' => true];
    }
    return ['success' => false, 'message' => 'Risk was not in this cycle.'];
}

/*****************************************************
 * FUNCTION: GET RISKS IN REVIEW CYCLE               *
 *****************************************************/
function get_cycle_risks($cycle_id) {
    $db = db_open();
    $stmt = $db->prepare("
        SELECT 
            r.id,
            (" . risk_sql_risks_id_display_expr('r') . ") AS display_risk_id,
            r.risk_code,
            rp.prefix_code,
            r.subject,
            r.assessment,
            r.status AS risk_status,
            r.category,
            c.name AS category_name,
            rs.CLASSIC_likelihood AS inherent_likelihood,
            rs.CLASSIC_impact AS inherent_impact,
            rs.calculated_risk AS inherent_risk_score,
            rs.current_likelihood,
            rs.current_impact,
            rs.current_risk AS current_risk_score,
            rs.target_likelihood,
            rs.target_impact,
            rs.target_risk AS target_risk_score,
            m.current_solution,
            m.security_requirements,
            rcr.added_at,
            rcr.added_by
        FROM review_cycle_risks rcr
        JOIN risks r ON rcr.risk_id = r.id
        LEFT JOIN risk_prefixes rp ON r.prefix_id = rp.id
        LEFT JOIN risk_scoring rs ON r.id = rs.id
        LEFT JOIN category c ON r.category = c.value
        LEFT JOIN mitigations m ON r.id = m.risk_id
        WHERE rcr.review_cycle_id = :cycle_id
        ORDER BY r.risk_code ASC
    ");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    // Decrypt encrypted fields
    foreach ($results as &$row) {
        $row['subject'] = try_decrypt($row['subject']);
        $row['assessment'] = try_decrypt($row['assessment'] ?? '');
        $row['current_solution'] = try_decrypt($row['current_solution'] ?? '');
        $row['security_requirements'] = try_decrypt($row['security_requirements'] ?? '');
    }
    return $results;
}

/*****************************************************
 * FUNCTION: GET CYCLE RISKS WITH EXPORT FIELDS      *
 *****************************************************/
function get_cycle_risks_export_rows($cycle_id) {
    $cycle_id = (int)$cycle_id;
    if ($cycle_id <= 0) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT
            r.id,
            (" . risk_sql_risks_id_display_expr('r') . ") AS display_risk_id,
            r.risk_code,
            r.subject,
            r.assessment,
            r.team_id,
            t_team.name AS team_name,
            rs.current_likelihood,
            rs.current_impact,
            rs.current_risk AS current_risk_score,
            rs.target_likelihood,
            rs.target_impact,
            rs.target_risk AS target_risk_score,
            m.current_solution,
            m.security_requirements,
            m.security_recommendations,
            m.planning_strategy,
            ps.name AS planning_strategy_name,
            GROUP_CONCAT(DISTINCT mt.name ORDER BY mt.name SEPARATOR ', ') AS mitigation_team_name
        FROM review_cycle_risks rcr
        JOIN risks r ON rcr.risk_id = r.id
        LEFT JOIN team t_team ON r.team_id = t_team.value
        LEFT JOIN risk_scoring rs ON r.id = rs.id
        LEFT JOIN mitigations m ON r.id = m.risk_id
        LEFT JOIN planning_strategy ps ON m.planning_strategy = ps.value
        LEFT JOIN mitigation_to_team mtt ON m.id = mtt.mitigation_id
        LEFT JOIN team mt ON mtt.team_id = mt.value
        WHERE rcr.review_cycle_id = :cycle_id
        GROUP BY r.id
        ORDER BY r.risk_code ASC
    ");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    if (!function_exists('get_list_of_asset_and_asset_group_names')) {
        require_once(realpath(__DIR__ . '/assets.php'));
    }

    foreach ($results as &$row) {
        $row['subject'] = try_decrypt($row['subject']);
        $row['assessment'] = try_decrypt($row['assessment'] ?? '');
        $row['current_solution'] = try_decrypt($row['current_solution'] ?? '');
        $row['security_requirements'] = try_decrypt($row['security_requirements'] ?? '');
        $row['security_recommendations'] = try_decrypt($row['security_recommendations'] ?? '');

        $row['affected_assets'] = '';
        if (function_exists('get_list_of_asset_and_asset_group_names')) {
            $asset_names = get_list_of_asset_and_asset_group_names((int)$row['id'], false);
            if (is_array($asset_names) && !empty($asset_names)) {
                $row['affected_assets'] = implode(', ', $asset_names);
            }
        }
    }
    unset($row);

    return $results;
}

/*****************************************************
 * FUNCTION: GET AVAILABLE RISKS NOT IN CYCLE        *
 * Scoped via get_risk_scope_filter (team_id,       *
 * center_id; owner fallback when RBAC_COMPAT_MODE)  *
 *****************************************************/
function get_available_risks_for_cycle($cycle_id) {
    $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;

    $db = db_open();

    $scope_filter = get_risk_scope_filter($user_id, null);

    $sql = "
        SELECT DISTINCT
            r.id,
            (" . risk_sql_risks_id_display_expr('r') . ") AS display_risk_id,
            r.risk_code,
            r.subject,
            r.assessment,
            r.status AS risk_status,
            r.team_id,
            t.name AS team_name,
            t.center_id,
            c.name AS center_name,
            c.prefix AS center_prefix,
            r.regulation AS regulation_id,
            f.name AS regulation_name,
            rs.calculated_risk AS inherent_risk_score,
            rs.current_risk AS current_risk_score,
            rs.target_risk AS target_risk_score
        FROM risks r
        LEFT JOIN risk_scoring rs ON r.id = rs.id
        LEFT JOIN team t ON r.team_id = t.value
        LEFT JOIN centers c ON t.center_id = c.id
        LEFT JOIN frameworks f ON r.regulation = f.value
        WHERE r.id NOT IN (
            SELECT risk_id FROM review_cycle_risks WHERE review_cycle_id = :cycle_id
        )
        AND r.team_id > 0
        AND " . $scope_filter . "
        ORDER BY r.id DESC
    ";

    $stmt = $db->prepare($sql);
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($results as &$row) {
        $row['subject'] = try_decrypt($row['subject']);
        $row['assessment'] = try_decrypt($row['assessment'] ?? '');
        $row['regulation_name'] = try_decrypt($row['regulation_name'] ?? '');
    }
    unset($row);
    return $results;
}

/*****************************************************
 * FUNCTION: COUNT RISKS IN REVIEW CYCLE             *
 *****************************************************/
function count_cycle_risks($cycle_id) {
    $db = db_open();
    $stmt = $db->prepare("SELECT COUNT(*) FROM review_cycle_risks WHERE review_cycle_id = :cycle_id");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $count = (int)$stmt->fetchColumn();
    db_close($db);
    return $count;
}

/*****************************************************
 * FUNCTION: CREATE CYCLE SNAPSHOTS ON APPROVAL      *
 *****************************************************/
function create_cycle_snapshots($cycle_id) {
    $risks = get_cycle_risks($cycle_id);
    if (empty($risks)) {
        return ['success' => false, 'message' => 'No risks in cycle to snapshot.'];
    }

    $user_id = get_cycle_user_info()['user_id'];
    $now = date('Y-m-d H:i:s');
    $db = db_open();
    $count = 0;

    $stmt = $db->prepare("
        INSERT INTO risk_review_snapshots (
            review_cycle_id, risk_id, risk_code, prefix_code,
            risk_name, risk_category, risk_assessment,
            cia_confidentiality, cia_integrity, cia_availability,
            inherent_likelihood, inherent_impact, inherent_risk_score,
            current_likelihood, current_impact, current_risk_score,
            current_solution,
            target_likelihood, target_impact, target_risk_score,
            security_requirements,
            snapshot_timestamp, created_by_user_id
        ) VALUES (
            :cycle_id, :risk_id, :risk_code, :prefix_code,
            :risk_name, :category, :assessment,
            :cia_c, :cia_i, :cia_a,
            :inh_l, :inh_i, :inh_s,
            :cur_l, :cur_i, :cur_s,
            :cur_sol,
            :tgt_l, :tgt_i, :tgt_s,
            :sec_req,
            :snapshot_ts, :user_id
        )
    ");

    foreach ($risks as $risk) {
        // Get CIA values from risk table
        $cia = get_risk_cia_values($risk['id']);

        $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
        $stmt->bindParam(':risk_id', $risk['id'], PDO::PARAM_INT);
        $risk_code = (string) ($risk['risk_code'] ?? '');
        $prefix_code = function_exists('resolve_risk_prefix_code')
            ? resolve_risk_prefix_code($risk)
            : (string) ($risk['prefix_code'] ?? '');
        $stmt->bindParam(':risk_code', $risk_code, PDO::PARAM_STR);
        $stmt->bindParam(':prefix_code', $prefix_code, PDO::PARAM_STR);
        $stmt->bindParam(':risk_name', $risk['subject'], PDO::PARAM_STR);
        $stmt->bindParam(':category', $risk['category_name'], PDO::PARAM_STR);
        $stmt->bindValue(':assessment', $risk['assessment'] ?? null);
        $stmt->bindValue(':cia_c', $cia['confidentiality_impact'] ?? null);
        $stmt->bindValue(':cia_i', $cia['integrity_impact'] ?? null);
        $stmt->bindValue(':cia_a', $cia['availability_impact'] ?? null);
        $stmt->bindValue(':inh_l', $risk['inherent_likelihood']);
        $stmt->bindValue(':inh_i', $risk['inherent_impact']);
        $stmt->bindValue(':inh_s', $risk['inherent_risk_score']);
        $stmt->bindValue(':cur_l', $risk['current_likelihood']);
        $stmt->bindValue(':cur_i', $risk['current_impact']);
        $stmt->bindValue(':cur_s', $risk['current_risk_score']);
        $stmt->bindValue(':cur_sol', $risk['current_solution'] ?? null);
        $stmt->bindValue(':tgt_l', $risk['target_likelihood']);
        $stmt->bindValue(':tgt_i', $risk['target_impact']);
        $stmt->bindValue(':tgt_s', $risk['target_risk_score']);
        $stmt->bindValue(':sec_req', $risk['security_requirements'] ?? null);
        $stmt->bindParam(':snapshot_ts', $now, PDO::PARAM_STR);
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);

        try {
            $stmt->execute();
            $count++;
        } catch (PDOException $e) {
            db_close($db);
            return ['success' => false, 'message' => 'Snapshot creation failed for risk ' . $risk['risk_code'] . ': ' . $e->getMessage()];
        }
    }

    db_close($db);
    log_review_cycle_event($cycle_id, 'snapshot_created', "Immutable snapshot created with {$count} risk records.");

    if (file_exists(realpath(__DIR__ . '/ce_risk_control_snapshot.php'))) {
        require_once realpath(__DIR__ . '/ce_risk_control_snapshot.php');
        $ctrl_snap = ce_risk_create_control_snapshots_for_cycle($cycle_id);
        if (empty($ctrl_snap['success'])) {
            return [
                'success' => false,
                'message' => $ctrl_snap['message'] ?? 'Control CE snapshot creation failed.',
            ];
        }
    }

    return ['success' => true, 'count' => $count];
}

/*****************************************************
 * FUNCTION: GET CIA VALUES FOR A RISK               *
 *****************************************************/
function get_risk_cia_values($risk_id) {
    $db = db_open();
    $fields = [];
    if (field_exists_in_table('confidentiality_impact', 'risks')) $fields[] = 'confidentiality_impact';
    if (field_exists_in_table('integrity_impact', 'risks')) $fields[] = 'integrity_impact';
    if (field_exists_in_table('availability_impact', 'risks')) $fields[] = 'availability_impact';

    if (empty($fields)) {
        db_close($db);
        return [];
    }

    $sql = "SELECT " . implode(', ', $fields) . " FROM risks WHERE id = :id";
    $stmt = $db->prepare($sql);
    $stmt->bindParam(':id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $result ?: [];
}

/*****************************************************
 * FUNCTION: GET CYCLE SNAPSHOTS                     *
 *****************************************************/
function get_cycle_snapshots($cycle_id) {
    $db = db_open();
    $stmt = $db->prepare("
        SELECT
            s.*,
            s.risk_id AS id,
            (" . risk_sql_display_id_expr('s.risk_id') . ") AS display_risk_id,
            s.risk_name AS subject,
            s.risk_category AS category_name,
            s.risk_assessment AS assessment,
            r.status AS risk_status
        FROM risk_review_snapshots s
        LEFT JOIN risks r ON s.risk_id = r.id
        WHERE s.review_cycle_id = :cycle_id 
        ORDER BY s.risk_code ASC
    ");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $results;
}

/*****************************************************
 * FUNCTION: GET ALL RISKS IN CYCLE FOR EXPORT       *
 *****************************************************/
function get_cycle_risks_for_export($cycle_id, $use_snapshot = false) {
    $cycle_id = (int)$cycle_id;
    $risks = get_cycle_risks_export_rows($cycle_id);

    if (!$use_snapshot) {
        return $risks;
    }

    $snapshots = get_cycle_snapshots($cycle_id);
    if (empty($snapshots)) {
        return $risks;
    }

    $snapshots_by_risk_id = [];
    foreach ($snapshots as $snapshot) {
        $snapshots_by_risk_id[(int)$snapshot['risk_id']] = $snapshot;
    }

    foreach ($risks as &$risk) {
        $risk_id = (int)$risk['id'];
        if (!isset($snapshots_by_risk_id[$risk_id])) {
            continue;
        }
        $snapshot = $snapshots_by_risk_id[$risk_id];

        if (isset($snapshot['risk_code']) && $snapshot['risk_code'] !== '') {
            $risk['risk_code'] = $snapshot['risk_code'];
        }
        if (!empty($snapshot['subject'])) {
            $risk['subject'] = $snapshot['subject'];
        }
        if (isset($snapshot['assessment']) && $snapshot['assessment'] !== '') {
            $risk['assessment'] = $snapshot['assessment'];
        }
        if (isset($snapshot['current_solution']) && $snapshot['current_solution'] !== '') {
            $risk['current_solution'] = $snapshot['current_solution'];
        }
        if (isset($snapshot['security_requirements']) && $snapshot['security_requirements'] !== '') {
            $risk['security_requirements'] = $snapshot['security_requirements'];
        }
        if (array_key_exists('current_likelihood', $snapshot)) {
            $risk['current_likelihood'] = $snapshot['current_likelihood'];
        }
        if (array_key_exists('current_impact', $snapshot)) {
            $risk['current_impact'] = $snapshot['current_impact'];
        }
        if (array_key_exists('current_risk_score', $snapshot)) {
            $risk['current_risk_score'] = $snapshot['current_risk_score'];
        }
        if (array_key_exists('target_likelihood', $snapshot)) {
            $risk['target_likelihood'] = $snapshot['target_likelihood'];
        }
        if (array_key_exists('target_impact', $snapshot)) {
            $risk['target_impact'] = $snapshot['target_impact'];
        }
        if (array_key_exists('target_risk_score', $snapshot)) {
            $risk['target_risk_score'] = $snapshot['target_risk_score'];
        }
    }
    unset($risk);

    return $risks;
}

/*****************************************************
 * FUNCTION: PLAIN TEXT FOR REVIEW CYCLE EXPORT     *
 *****************************************************/
function review_cycle_export_plain_text($value) {
    $text = strip_tags(html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8'));
    return preg_replace('/\s+/u', ' ', trim($text));
}

/*****************************************************
 * FUNCTION: SANITIZE EXPORT FILENAME                *
 *****************************************************/
function review_cycle_sanitize_filename($name) {
    $name = preg_replace('/[^a-zA-Z0-9._-]+/', '_', (string)$name);
    $name = trim($name, '_');
    return $name !== '' ? $name : 'export';
}

/*****************************************************
 * FUNCTION: REVIEW CYCLE EXPORT COLUMN HEADERS      *
 *****************************************************/
function review_cycle_export_headers() {
    global $lang;

    return [
        $lang['RiskID'] ?? 'Risk ID',
        $lang['Subject'] ?? 'Subject',
        $lang['RiskAssessment'] ?? 'Risk Assessment',
        $lang['AffectedAssets'] ?? 'Affected Assets',
        $lang['Team'] ?? 'Team',
        $lang['CurrentSolution'] ?? 'Current Solution',
        $lang['CurrentImpact'] ?? 'Current Impact',
        $lang['CurrentLikelihood'] ?? 'Current Likelihood',
        $lang['CurrentRisk'] ?? 'Current Risk',
        $lang['PlanningStrategy'] ?? 'Planning Strategy',
        $lang['SecurityRequirements'] ?? 'Security Requirements',
        $lang['SecurityRecommendations'] ?? 'Security Recommendations',
        $lang['TargetImpact'] ?? 'Target Impact',
        $lang['TargetLikelihood'] ?? 'Target Likelihood',
        $lang['TargetRisk'] ?? 'Target Risk',
        $lang['MitigationTeam'] ?? 'Mitigation Team',
    ];
}

/*****************************************************
 * FUNCTION: BUILD EXPORT ROW FROM RISK RECORD       *
 *****************************************************/
function review_cycle_export_row_from_risk(array $risk) {
    return [
        $risk['risk_code'] ?? '',
        review_cycle_export_plain_text($risk['subject'] ?? ''),
        review_cycle_export_plain_text($risk['assessment'] ?? ''),
        review_cycle_export_plain_text($risk['affected_assets'] ?? ''),
        $risk['team_name'] ?? '',
        review_cycle_export_plain_text($risk['current_solution'] ?? ''),
        $risk['current_impact'] ?? '',
        $risk['current_likelihood'] ?? '',
        $risk['current_risk_score'] ?? '',
        $risk['planning_strategy_name'] ?? '',
        review_cycle_export_plain_text($risk['security_requirements'] ?? ''),
        review_cycle_export_plain_text($risk['security_recommendations'] ?? ''),
        $risk['target_impact'] ?? '',
        $risk['target_likelihood'] ?? '',
        $risk['target_risk_score'] ?? '',
        $risk['mitigation_team_name'] ?? '',
    ];
}

/*****************************************************
 * FUNCTION: SEND REVIEW CYCLE RISKS AS XLSX         *
 *****************************************************/
function review_cycle_send_xlsx($filename, $sheet_title, array $headers, array $rows) {
    global $escaper;

    if (function_exists('setupPhpSpreadsheetFormulaSuppression')) {
        setupPhpSpreadsheetFormulaSuppression();
    }

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $spreadsheet->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle(mb_substr($sheet_title, 0, 31));

    $col = 1;
    foreach ($headers as $header) {
        $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . '1';
        $sheet->setCellValue($cell, (string)$header);
        $sheet->getStyle($cell)->getFont()->setBold(true);
        $col++;
    }

    $row_index = 2;
    foreach ($rows as $row) {
        $col = 1;
        foreach ($row as $value) {
            $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . (string)$row_index;
            $sheet->setCellValueExplicit(
                $cell,
                (string)$value,
                \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
            );
            $col++;
        }
        $row_index++;
    }

    $maxCol = count($headers);
    for ($c = 1; $c <= $maxCol; $c++) {
        $sheet->getColumnDimension(
            \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c)
        )->setAutoSize(true);
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $escaper->escapeUrl($filename) . '"');
    header('Cache-Control: max-age=0');
    header('Pragma: public');

    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}

/*****************************************************
 * FUNCTION: DOWNLOAD ALL RISKS IN CYCLE (XLSX)      *
 *****************************************************/
function download_review_cycle_xlsx($cycle) {
    $cycle_id = (int)$cycle['id'];
    $use_snapshot = ($cycle['status'] === 'Approved');

    $risks = get_cycle_risks_for_export($cycle_id, $use_snapshot);
    if (empty($risks)) {
        header('HTTP/1.0 404 Not Found');
        echo 'No risks in this review cycle to export.';
        exit;
    }

    $cycle_label = review_cycle_sanitize_filename($cycle['cycle_name'] ?? ('cycle_' . $cycle_id));
    $filename = $cycle_label . '_risks.xlsx';

    $headers = review_cycle_export_headers();
    $rows = [];
    foreach ($risks as $risk) {
        $rows[] = review_cycle_export_row_from_risk($risk);
    }

    review_cycle_send_xlsx($filename, 'Risks in Cycle', $headers, $rows);
}

/*****************************************************
 * FUNCTION: CHECK IF RISK IS LOCKED BY APPROVED     *
 * CYCLE (score-impacting fields cannot change)      *
 *****************************************************/
function is_risk_locked_by_cycle($risk_id) {
    $db = db_open();
    $stmt = $db->prepare("
        SELECT rc.id, rc.cycle_name, rc.status
        FROM review_cycle_risks rcr
        JOIN risk_review_cycles rc ON rcr.review_cycle_id = rc.id
        WHERE rcr.risk_id = :risk_id AND rc.status = 'Approved'
        LIMIT 1
    ");
    $stmt->bindParam(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $result ?: false;
}

/*****************************************************
 * FUNCTION: GET LOCKED FIELDS FOR APPROVED RISKS    *
 *****************************************************/
function get_locked_risk_fields() {
    return [
        'CLASSIC_likelihood',
        'CLASSIC_impact',
        'current_likelihood',
        'current_impact',
        'target_likelihood',
        'target_impact',
        'risk_code',
    ];
}

/*****************************************************
 * FUNCTION: VALIDATE RISK SCORE UPDATE AGAINST LOCK *
 *****************************************************/
function validate_risk_update_against_lock($risk_id, $fields_being_updated = []) {
    $lock = is_risk_locked_by_cycle($risk_id);
    if (!$lock) return ['locked' => false];

    $locked_fields = get_locked_risk_fields();
    $blocked = array_intersect($fields_being_updated, $locked_fields);

    if (!empty($blocked)) {
        $msg = "Risk is locked by approved Review Cycle \"{$lock['cycle_name']}\" (ID: {$lock['id']}). " .
               "Locked fields: " . implode(', ', $blocked) . ". Create a new Review Cycle to change scoring.";
        log_review_cycle_event($lock['id'], 'edit_blocked', $msg . " Risk ID: " . (risk_get_display_id((int) $risk_id)));
        return ['locked' => true, 'message' => $msg, 'cycle' => $lock, 'blocked_fields' => $blocked];
    }

    return ['locked' => false];
}

/*****************************************************
 * FUNCTION: CHECK SCORING LOCK FOR RISK             *
 * Dùng chung cho tất cả hàm update scoring.         *
 * Trả về false nếu không bị lock, hoặc chặn + return*
 * error message nếu risk nằm trong approved cycle.  *
 *****************************************************/
function check_scoring_lock($risk_id) {
    $id_for_lock = risk_parse_input_id($risk_id);
    $lock = is_risk_locked_by_cycle($id_for_lock);
    if ($lock) {
        $msg = "Risk is locked by approved Review Cycle \"{$lock['cycle_name']}\" (ID: {$lock['id']}). " .
               "All scoring fields (likelihood, impact, inherent, residual) are frozen. Create a new Review Cycle to change scoring.";
        log_review_cycle_event($lock['id'], 'edit_blocked', $msg . " Risk ID: {$risk_id}");
        return $msg;
    }
    return false;
}

/*****************************************************
 * FUNCTION: LOG REVIEW CYCLE EVENT                  *
 *****************************************************/
function log_review_cycle_event($cycle_id, $action, $description) {
    $uinfo = get_cycle_user_info();
    $user_id = $uinfo['user_id'];
    $username = $uinfo['username'];
    $role = $uinfo['role'];
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';

    if ($user_id <= 0) return; // No users in DB, skip logging

    try {
        $db = db_open();
        $stmt = $db->prepare("
            INSERT INTO risk_review_cycle_logs 
                (review_cycle_id, action, description, user_id, username, role, ip_address, user_agent)
            VALUES 
                (:cycle_id, :action, :description, :user_id, :username, :role, :ip, :ua)
        ");
        $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
        $stmt->bindParam(':action', $action, PDO::PARAM_STR);
        $stmt->bindParam(':description', $description, PDO::PARAM_STR);
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':username', $username, PDO::PARAM_STR);
        $stmt->bindParam(':role', $role, PDO::PARAM_STR);
        $stmt->bindParam(':ip', $ip, PDO::PARAM_STR);
        $stmt->bindParam(':ua', $ua, PDO::PARAM_STR);
        $stmt->execute();
        db_close($db);
    } catch (PDOException $e) {
        // Log failure should not break the main operation
        error_log("Review cycle audit log failed: " . $e->getMessage());
    }
}

/*****************************************************
 * FUNCTION: GET REVIEW CYCLE AUDIT LOG              *
 *****************************************************/
function get_review_cycle_logs($cycle_id) {
    $db = db_open();
    $stmt = $db->prepare("
        SELECT * FROM risk_review_cycle_logs 
        WHERE review_cycle_id = :cycle_id 
        ORDER BY created_at DESC
    ");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $results;
}

/*****************************************************
 * FUNCTION: DELETE REVIEW CYCLE (Draft only)        *
 *****************************************************/
function delete_review_cycle($cycle_id) {
    $cycle = get_review_cycle($cycle_id);
    if (!$cycle) return ['success' => false, 'message' => 'Cycle not found.'];
    if ($cycle['status'] !== 'Draft') {
        return ['success' => false, 'message' => 'Only Draft cycles can be deleted.'];
    }

    $uinfo = get_cycle_user_info();
    $actorId = (int) ($uinfo['user_id'] ?? 0);
    $db = db_open();
    try {
        $result = rc_retention_delete_cycle($db, (int) $cycle_id, $actorId, 'draft_delete', 'Draft', null, true);
        db_close($db);
        return [
            'success' => true,
            'message' => 'Review Cycle deleted.',
            'operation_id' => $result['operation_id'] ?? null,
        ];
    } catch (Throwable $e) {
        db_close($db);
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/*=============================================================
 * CENTER & FRAMEWORK LOOKUP TABLE FUNCTIONS
 *=============================================================*/

/***********************************************
 * FUNCTION: GET ALL CENTERS                   *
 ***********************************************/
function get_review_cycle_centers() {
    $db = db_open();
    $stmt = $db->prepare("SELECT id as value, name FROM centers ORDER BY name ASC");
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $results;
}

/***********************************************
 * FUNCTION: ADD CENTER                        *
 ***********************************************/
function add_review_cycle_center($name) {
    $name = trim($name);
    if ($name === '') return ['success' => false, 'message' => 'Center name is required.'];

    $db = db_open();
    // Check duplicate
    $stmt = $db->prepare("SELECT value FROM review_cycle_centers WHERE name = :name LIMIT 1");
    $stmt->bindParam(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetch()) {
        db_close($db);
        return ['success' => false, 'message' => 'Center "' . $name . '" already exists.'];
    }

    $stmt = $db->prepare("INSERT INTO review_cycle_centers (name) VALUES (:name)");
    $stmt->bindParam(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    $id = (int)$db->lastInsertId();
    db_close($db);
    return ['success' => true, 'id' => $id];
}

/***********************************************
 * FUNCTION: UPDATE CENTER                     *
 ***********************************************/
function update_review_cycle_center($id, $name) {
    $name = trim($name);
    if ($name === '') return ['success' => false, 'message' => 'Center name is required.'];

    $db = db_open();
    $stmt = $db->prepare("UPDATE review_cycle_centers SET name = :name WHERE value = :id");
    $stmt->bindParam(':name', $name, PDO::PARAM_STR);
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
    return ['success' => true];
}

/***********************************************
 * FUNCTION: SET CENTER DIRECTOR               *
 ***********************************************/
function set_center_director($center_id, $user_id) {
    $center_id = (int) $center_id;
    $user_id = (int) $user_id; // 0 = unset

    require_once realpath(__DIR__ . '/rbac_unified_store.php');

    $created_by = (int) ($_SESSION['uid'] ?? 0) ?: null;
    $result = rbac_store_replace_role_holder(
        'CENTER_DIRECTOR',
        'CENTER',
        $center_id > 0 ? $center_id : null,
        null,
        $user_id,
        $created_by
    );

    return [
        'success' => $result['success'],
        'affected' => (int) ($result['affected'] ?? 0),
        'message' => $result['message'] ?? null,
    ];
}

/***********************************************
 * FUNCTION: SET TEAM LEADER                   *
 ***********************************************/
function set_team_leader($team_id, $user_id) {
    $team_id = (int)$team_id;
    $user_id = (int)$user_id;  // 0 = unset
    $db = db_open();
    
    // Get team's center_id
    $stmt = $db->prepare("SELECT center_id FROM team WHERE value = :team_id LIMIT 1");
    $stmt->bindParam(':team_id', $team_id, PDO::PARAM_INT);
    $stmt->execute();
    $team = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$team) {
        db_close($db);
        return ['success' => false, 'message' => 'Team not found.', 'affected' => 0];
    }
    
    $center_id = (int) $team['center_id'];
    db_close($db);

    require_once realpath(__DIR__ . '/rbac_unified_store.php');

    $created_by = (int) ($_SESSION['uid'] ?? 0) ?: null;
    $result = rbac_store_replace_role_holder(
        'TEAM_LEAD',
        'TEAM',
        $center_id,
        $team_id,
        $user_id,
        $created_by
    );

    return [
        'success' => $result['success'],
        'affected' => (int) ($result['affected'] ?? 0),
        'message' => $result['message'] ?? null,
    ];
}

/***********************************************
 * FUNCTION: GET TEAMS WITH LEADERS            *
 ***********************************************/
function get_teams_with_leaders() {
    if (!function_exists('rbac_scope_team_lead_slug_sql_in')) {
        require_once realpath(__DIR__ . '/rbac_scope.php');
    }
    $team_lead_slugs = rbac_scope_team_lead_slug_sql_in();

    $db = db_open();
    $stmt = $db->prepare("
        SELECT t.value, t.name,
               rs.user_id AS leader_id,
               u.name AS leader_name, u.username AS leader_username
        FROM team t
        LEFT JOIN role_scopes rs ON t.value = rs.team_id
            AND rs.scope_type = 'TEAM'
            AND rs.role_id IN (SELECT id FROM roles WHERE slug IN ({$team_lead_slugs}))
        LEFT JOIN user u ON rs.user_id = u.value
        ORDER BY t.name ASC
    ");
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $results;
}

/***********************************************
 * FUNCTION: GET CENTERS WITH DIRECTORS        *
 ***********************************************/
function get_centers_with_directors() {
    $db = db_open();
    $stmt = $db->prepare("
        SELECT c.id AS value, c.name,
               rs.user_id AS director_id,
               u.name AS director_name, u.username AS director_username
        FROM centers c
        LEFT JOIN role_scopes rs ON c.id = rs.center_id
            AND rs.scope_type = 'CENTER'
            AND rs.team_id IS NULL
        LEFT JOIN roles r ON r.id = rs.role_id AND r.slug = 'CENTER_DIRECTOR'
        LEFT JOIN user u ON rs.user_id = u.value
        ORDER BY c.name ASC
    ");
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $results;
}

/***********************************************
 * FUNCTION: DELETE CENTER                     *
 ***********************************************/
function delete_review_cycle_center($id) {
    $db = db_open();
    // Check if in use
    $stmt = $db->prepare("SELECT COUNT(*) FROM risk_review_cycles WHERE center_id = :id");
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    if ((int)$stmt->fetchColumn() > 0) {
        db_close($db);
        return ['success' => false, 'message' => 'Cannot delete center: it is in use by a review cycle.'];
    }

    $stmt = $db->prepare("DELETE FROM review_cycle_centers WHERE value = :id");
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
    return ['success' => true];
}

/***********************************************
 * FUNCTION: GET ALL FRAMEWORKS                *
 ***********************************************/
function get_review_cycle_frameworks() {
    $db = db_open();
    $stmt = $db->prepare("SELECT value, name FROM review_cycle_frameworks ORDER BY name ASC");
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $results;
}

/***********************************************
 * FUNCTION: ADD FRAMEWORK                     *
 ***********************************************/
function add_review_cycle_framework($name) {
    $name = trim($name);
    if ($name === '') return ['success' => false, 'message' => 'Framework name is required.'];

    $db = db_open();
    $stmt = $db->prepare("SELECT value FROM review_cycle_frameworks WHERE name = :name LIMIT 1");
    $stmt->bindParam(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetch()) {
        db_close($db);
        return ['success' => false, 'message' => 'Framework "' . $name . '" already exists.'];
    }

    $stmt = $db->prepare("INSERT INTO review_cycle_frameworks (name) VALUES (:name)");
    $stmt->bindParam(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    $id = (int)$db->lastInsertId();
    db_close($db);
    return ['success' => true, 'id' => $id];
}

/***********************************************
 * FUNCTION: UPDATE FRAMEWORK                  *
 ***********************************************/
function update_review_cycle_framework($id, $name) {
    $name = trim($name);
    if ($name === '') return ['success' => false, 'message' => 'Framework name is required.'];

    $db = db_open();
    $stmt = $db->prepare("UPDATE review_cycle_frameworks SET name = :name WHERE value = :id");
    $stmt->bindParam(':name', $name, PDO::PARAM_STR);
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
    return ['success' => true];
}

/***********************************************
 * FUNCTION: DELETE FRAMEWORK                  *
 ***********************************************/
function delete_review_cycle_framework($id) {
    $db = db_open();
    // Check if in use
    $stmt = $db->prepare("SELECT COUNT(*) FROM review_cycle_to_framework WHERE framework_id = :id");
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    if ((int)$stmt->fetchColumn() > 0) {
        db_close($db);
        return ['success' => false, 'message' => 'Cannot delete framework: it is in use by a review cycle.'];
    }

    $stmt = $db->prepare("DELETE FROM review_cycle_frameworks WHERE value = :id");
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
    return ['success' => true];
}

/***********************************************
 * FUNCTION: GET CYCLE FRAMEWORKS              *
 * Returns frameworks assigned to a cycle      *
 ***********************************************/
function get_cycle_frameworks($cycle_id) {
    $db = db_open();
    $stmt = $db->prepare("
        SELECT f.value, f.name 
        FROM review_cycle_to_framework cf
        JOIN review_cycle_frameworks f ON cf.framework_id = f.value
        WHERE cf.review_cycle_id = :cycle_id
        ORDER BY f.name ASC
    ");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $results;
}

/***********************************************
 * FUNCTION: SET CYCLE FRAMEWORKS              *
 * Replaces all framework assignments          *
 ***********************************************/
function set_cycle_frameworks($cycle_id, $framework_ids) {
    $db = db_open();
    // Clear existing
    $stmt = $db->prepare("DELETE FROM review_cycle_to_framework WHERE review_cycle_id = :cycle_id");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();

    // Insert new
    if (!empty($framework_ids)) {
        $stmt = $db->prepare("INSERT INTO review_cycle_to_framework (review_cycle_id, framework_id) VALUES (:cycle_id, :fw_id)");
        foreach ($framework_ids as $fw_id) {
            $fw_id = (int)$fw_id;
            if ($fw_id > 0) {
                $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
                $stmt->bindParam(':fw_id', $fw_id, PDO::PARAM_INT);
                $stmt->execute();
            }
        }
    }
    db_close($db);
}

/***********************************************
 * FUNCTION: GET CENTER NAME BY ID             *
 ***********************************************/
function get_center_name_by_id($center_id) {
    $db = db_open();
    $stmt = $db->prepare("SELECT name FROM centers WHERE id = :id LIMIT 1");
    $stmt->bindParam(':id', $center_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $row ? $row['name'] : '';
}

/***********************************************
 * 2-LEVEL APPROVAL WORKFLOW FUNCTIONS         *
 * Reviewers resolved via role_scopes           *
 * (TEAM_LEAD / CENTER_DIRECTOR) aligned        *
 * with admin/centers.php + User Scope Mgmt.    *
 ***********************************************/

/***********************************************
 * FUNCTION: GET TEAM LEAD USER ID (L1)        *
 * Level 1 reviewer from role_scopes (TEAM_LEAD)*
 ***********************************************/
function get_team_team_lead_user_id($team_id) {
    $team_id = (int)$team_id;
    if ($team_id <= 0) {
        return 0;
    }

    if (!function_exists('rbac_scope_team_lead_slug_sql_in')) {
        require_once realpath(__DIR__ . '/rbac_scope.php');
    }
    $team_lead_slugs = rbac_scope_team_lead_slug_sql_in();

    $db = db_open();
    $stmt = $db->prepare("
        SELECT rs.user_id
        FROM role_scopes rs
        INNER JOIN roles r ON r.id = rs.role_id
        WHERE rs.team_id = :team_id
          AND rs.scope_type = 'TEAM'
          AND r.slug IN ({$team_lead_slugs})
        ORDER BY rs.id ASC
        LIMIT 1
    ");
    $stmt->bindParam(':team_id', $team_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ? (int)$row['user_id'] : 0;
}

/**
 * @deprecated Use get_team_team_lead_user_id()
 */
function get_team_department_head_user_id($team_id) {
    return get_team_team_lead_user_id($team_id);
}

/***********************************************
 * FUNCTION: GET CENTER DIRECTOR USER ID       *
 * Level 2 reviewer from role_scopes           *
 * Uses centers.id (same as risk_review_cycles)*
 ***********************************************/
function get_center_director_user_id($center_id) {
    $center_id = (int)$center_id;
    if ($center_id <= 0) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT rs.user_id
        FROM role_scopes rs
        INNER JOIN roles r ON r.id = rs.role_id
        WHERE rs.center_id = :center_id
          AND rs.scope_type = 'CENTER'
          AND rs.team_id IS NULL
          AND r.slug = 'CENTER_DIRECTOR'
        ORDER BY rs.id ASC
        LIMIT 1
    ");
    $stmt->bindParam(':center_id', $center_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ? (int)$row['user_id'] : 0;
}

/***********************************************
 * FUNCTION: GET RISK PRIMARY TEAM ID          *
 * Team assignment from risks.team_id only     *
 ***********************************************/
/***********************************************
 * FUNCTION: GET USER TEAM LEAD TEAM IDS       *
 * Teams where user is TEAM_LEAD (TEAM scope)   *
 ***********************************************/
function get_user_team_lead_team_ids($user_id) {
    $user_id = (int)$user_id;
    if ($user_id <= 0) {
        return [];
    }

    if (!function_exists('rbac_scope_team_lead_slug_sql_in')) {
        require_once realpath(__DIR__ . '/rbac_scope.php');
    }
    $team_lead_slugs = rbac_scope_team_lead_slug_sql_in();

    $db = db_open();
    $stmt = $db->prepare("
        SELECT DISTINCT rs.team_id
        FROM role_scopes rs
        INNER JOIN roles r ON r.id = rs.role_id
        WHERE rs.user_id = :user_id
          AND rs.scope_type = 'TEAM'
          AND r.slug IN ({$team_lead_slugs})
          AND rs.team_id IS NOT NULL
          AND rs.team_id > 0
    ");
    $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $team_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    db_close($db);

    return array_values(array_filter($team_ids));
}

/**
 * @deprecated Use get_user_team_lead_team_ids()
 */
function get_user_department_head_team_ids($user_id) {
    return get_user_team_lead_team_ids($user_id);
}

/***********************************************
 * FUNCTION: RISK CONTEXT FOR CYCLE APPROVAL   *
 * Level 1: risks row; Level 2: cycle center    *
 ***********************************************/
function review_cycle_approval_risk_for_rbac($approval) {
    if (empty($approval) || !is_array($approval)) {
        return null;
    }

    if (isset($approval['risk']) && is_array($approval['risk'])) {
        return $approval['risk'];
    }

    $level = (int)($approval['approval_level'] ?? 0);

    if ($level === 2) {
        $cycle_id = (int)($approval['review_cycle_id'] ?? 0);
        if ($cycle_id <= 0) {
            return null;
        }
        $cycle = get_review_cycle($cycle_id);
        if (!$cycle) {
            return null;
        }
        return [
            'id' => 0,
            'team_id' => 0,
            'center_id' => (int)($cycle['center_id'] ?? 0),
        ];
    }

    if ($level === 1) {
        $risk_id = (int)($approval['risk_id'] ?? 0);
        if ($risk_id <= 0) {
            return null;
        }

        $team_id = isset($approval['risk_team_id']) ? (int)$approval['risk_team_id'] : 0;
        $center_id = isset($approval['risk_center_id']) ? (int)$approval['risk_center_id'] : 0;

        if ($team_id > 0 && $center_id > 0) {
            return [
                'id' => $risk_id,
                'team_id' => $team_id,
                'center_id' => $center_id,
            ];
        }

        $db = db_open();
        $stmt = $db->prepare("SELECT id, team_id, center_id FROM risks WHERE id = :risk_id LIMIT 1");
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        if (!$row) {
            return null;
        }

        return [
            'id' => (int)$row['id'],
            'team_id' => (int)($row['team_id'] ?? 0),
            'center_id' => (int)($row['center_id'] ?? 0),
        ];
    }

    return null;
}

/***********************************************
 * FUNCTION: RBAC CAN APPROVE REVIEW CYCLE     *
 * Authority: rbac_assignments (not reviewer_id)*
 * reviewer_id is metadata / notifications only  *
 ***********************************************/
function rbac_can_approve_cycle($user_id, $approval, $level) {
    if (function_exists('is_risk_supervisor_role') && is_risk_supervisor_role((int) $user_id)) {
        return false;
    }
    $user_id = (int)$user_id;
    $level = (int)$level;

    if ($user_id <= 0 || empty($approval)) {
        return false;
    }

    if ((int)($approval['approval_level'] ?? 0) !== $level) {
        return false;
    }

    if (!function_exists('can_approve_level_1')) {
        require_once(realpath(__DIR__ . '/permissions.php'));
    }

    $risk = review_cycle_approval_risk_for_rbac($approval);
    if ($risk === null) {
        return false;
    }

    $approval['risk'] = $risk;

    if ($level === 1 && can_approve_level_1($user_id, $risk)) {
        return true;
    }

    if ($level === 2 && can_approve_level_2($user_id, $risk)) {
        return true;
    }

    return false;
}

/***********************************************
 * FUNCTION: USER CAN PROCESS LEVEL 1 APPROVAL *
 * @deprecated Use rbac_can_approve_cycle($user_id, $approval, 1)
 ***********************************************/
function user_can_process_level1_approval($user_id, $approval) {
    return rbac_can_approve_cycle((int)$user_id, $approval, 1);
}

function get_risk_primary_team_id($risk_id) {
    $risk_id = (int)$risk_id;
    if ($risk_id <= 0) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare("SELECT team_id FROM risks WHERE id = :risk_id AND team_id > 0");
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $team_id = (int)$stmt->fetchColumn();
    db_close($db);

    return $team_id;
}

/***********************************************
 * FUNCTION: RISK HAS TEAM ASSIGNMENT          *
 ***********************************************/
function risk_has_team_assignment($risk_id) {
    return get_risk_primary_team_id($risk_id) > 0;
}

/***********************************************
 * FUNCTION: GET CYCLE RISKS MISSING TEAM      *
 ***********************************************/
function get_cycle_risks_missing_team($cycle_id) {
    $cycle_id = (int)$cycle_id;
    $db = db_open();
    $stmt = $db->prepare("
        SELECT rcr.risk_id, (" . risk_sql_display_id_expr('rcr.risk_id') . ") AS display_risk_id, r.risk_code
        FROM review_cycle_risks rcr
        INNER JOIN risks r ON r.id = rcr.risk_id
        WHERE rcr.review_cycle_id = :cycle_id
          AND (r.team_id IS NULL OR r.team_id = 0)
        ORDER BY rcr.risk_id
    ");
    $stmt->bindValue(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $rows;
}

/***********************************************
 * FUNCTION: GET DISTINCT TEAMS FOR CYCLE      *
 ***********************************************/
function get_distinct_team_ids_for_cycle($cycle_id) {
    $cycle_id = (int)$cycle_id;
    $db = db_open();
    $stmt = $db->prepare("
        SELECT DISTINCT r.team_id
        FROM review_cycle_risks rcr
        INNER JOIN risks r ON r.id = rcr.risk_id
        WHERE rcr.review_cycle_id = :cycle_id
          AND r.team_id > 0
    ");
    $stmt->bindValue(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $teams = $stmt->fetchAll(PDO::FETCH_COLUMN);
    db_close($db);
    return $teams;
}

/***********************************************
 * FUNCTION: VALIDATE CYCLE FOR SUBMISSION     *
 * Pre-flight checks before submit             *
 ***********************************************/
function validate_cycle_for_submission($cycle_id) {
    $db = db_open();
    $cycle_id = (int)$cycle_id;

    $teams = get_distinct_team_ids_for_cycle($cycle_id);

    $missing_team_risks = get_cycle_risks_missing_team($cycle_id);
    $no_team = count($missing_team_risks);

    if ($no_team > 0) {
        $labels = [];
        foreach ($missing_team_risks as $row) {
            $labels[] = !empty($row['risk_code'])
                ? $row['risk_code']
                : ('Risk #' . (int)$row['display_risk_id']);
        }
        $list = implode(', ', $labels);
        db_close($db);
        return [
            'valid' => false,
            'message' => "{$no_team} risk(s) in this cycle have no team assigned ({$list}). "
                . "Open each risk under Management, assign a Team, save, then submit again.",
        ];
    }

    if (empty($teams)) {
        db_close($db);
        return ['valid' => false, 'message' => 'No teams found for risks in this cycle.'];
    }

    // Validate each team has a Team Lead (Level 1) in role_scopes
    foreach ($teams as $team_id) {
        $stmt = $db->prepare("SELECT name FROM team WHERE value = :id");
        $stmt->bindParam(':id', $team_id, PDO::PARAM_INT);
        $stmt->execute();
        $team = $stmt->fetch(PDO::FETCH_ASSOC);
        $leader_id = get_team_team_lead_user_id((int)$team_id);
        if (!$leader_id) {
            $team_name = $team ? $team['name'] : "ID {$team_id}";
            db_close($db);
            return ['valid' => false, 'message' => "Team \"{$team_name}\" does not have an assigned Team Lead. Assign via User Scope Management before submitting."];
        }
    }

    // Validate center has a Center Director (Level 2) in rbac_assignments
    $cycle = get_review_cycle($cycle_id);
    $center_id = (int)($cycle['center_id'] ?? 0);
    if ($center_id > 0) {
        $director_id = get_center_director_user_id($center_id);
        if (!$director_id) {
            $center_name = get_center_name_by_id($center_id) ?: "ID {$center_id}";
            db_close($db);
            return ['valid' => false, 'message' => "Center \"{$center_name}\" does not have an assigned Center Director. Assign via User Scope Management before submitting."];
        }
    }

    db_close($db);
    return ['valid' => true];
}

/***********************************************
 * FUNCTION: CREATE LEVEL 1 APPROVALS          *
 * One approval per risk; reviewer = DEPARTMENT*
 * _HEAD on team via rbac_assignments.         *
 ***********************************************/
/***********************************************
 * FUNCTION: SYNC LEVEL 1 REVIEWERS FOR CYCLE  *
 * Align pending L1 reviewer_id with each      *
 * risk's current team TEAM_LEAD               *
 ***********************************************/
function sync_level1_approval_reviewers_for_cycle($cycle_id) {
    $cycle_id = (int)$cycle_id;
    $current_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 1;
    $db = db_open();

    $stmt = $db->prepare("
        SELECT rcr.risk_id, r.team_id
        FROM review_cycle_risks rcr
        INNER JOIN risks r ON r.id = rcr.risk_id
        WHERE rcr.review_cycle_id = :cycle_id
          AND r.team_id > 0
    ");
    $stmt->bindValue(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $cycle_risks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $created_count = 0;
    $updated_count = 0;
    $teams_missing_leader = [];

    foreach ($cycle_risks as $row) {
        $risk_id = (int)$row['risk_id'];
        $team_id = (int)$row['team_id'];
        $leader_id = get_team_team_lead_user_id($team_id);

        if (!$leader_id) {
            $teams_missing_leader[$team_id] = true;
            continue;
        }

        // Remove stale pending rows for this risk (e.g. after team change)
        $stmt = $db->prepare("
            DELETE FROM review_cycle_risk_approvals
            WHERE review_cycle_id = :cycle_id
              AND risk_id = :risk_id
              AND approval_level = 1
              AND status = 'Pending'
              AND reviewer_id != :reviewer_id
        ");
        $stmt->bindValue(':cycle_id', $cycle_id, PDO::PARAM_INT);
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':reviewer_id', $leader_id, PDO::PARAM_INT);
        $stmt->execute();

        $stmt = $db->prepare("
            UPDATE review_cycle_risk_approvals
            SET reviewer_id = :reviewer_id
            WHERE review_cycle_id = :cycle_id
              AND risk_id = :risk_id
              AND approval_level = 1
              AND status = 'Pending'
        ");
        $stmt->bindValue(':reviewer_id', $leader_id, PDO::PARAM_INT);
        $stmt->bindValue(':cycle_id', $cycle_id, PDO::PARAM_INT);
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() > 0) {
            $updated_count++;
        }

        $stmt = $db->prepare("
            SELECT id FROM review_cycle_risk_approvals
            WHERE review_cycle_id = :cycle_id
              AND risk_id = :risk_id
              AND approval_level = 1
            LIMIT 1
        ");
        $stmt->bindValue(':cycle_id', $cycle_id, PDO::PARAM_INT);
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->fetchColumn()) {
            continue;
        }

        $stmt = $db->prepare("
            INSERT INTO review_cycle_risk_approvals
                (review_cycle_id, risk_id, approval_level, reviewer_id, status, created_by)
            VALUES (:cycle_id, :risk_id, 1, :reviewer_id, 'Pending', :created_by)
        ");
        $stmt->bindValue(':cycle_id', $cycle_id, PDO::PARAM_INT);
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':reviewer_id', $leader_id, PDO::PARAM_INT);
        $stmt->bindValue(':created_by', $current_user_id, PDO::PARAM_INT);
        $stmt->execute();
        $created_count++;
    }

    db_close($db);

    return [
        'created' => $created_count,
        'updated' => $updated_count,
        'teams_missing_leader' => array_keys($teams_missing_leader),
    ];
}

function create_level1_approvals($cycle_id) {
    $cycle_id = (int)$cycle_id;

    $team_ids = get_distinct_team_ids_for_cycle($cycle_id);
    if (empty($team_ids)) {
        return ['success' => false, 'message' => 'No teams found for risks in this cycle. Please ensure risks have team assignments.'];
    }

    foreach ($team_ids as $team_id) {
        $leader_id = get_team_team_lead_user_id((int)$team_id);
        if (!$leader_id) {
            $db = db_open();
            $stmt = $db->prepare("SELECT name FROM team WHERE value = :id");
            $stmt->bindValue(':id', (int)$team_id, PDO::PARAM_INT);
            $stmt->execute();
            $team = $stmt->fetch(PDO::FETCH_ASSOC);
            db_close($db);
            $team_name = $team ? $team['name'] : "ID {$team_id}";
            return ['success' => false, 'message' => "Team \"{$team_name}\" does not have an assigned Team Lead. Assign via User Scope Management."];
        }
    }

    $sync = sync_level1_approval_reviewers_for_cycle($cycle_id);
    $total = $sync['created'] + $sync['updated'];

    if ($total === 0 && !empty($sync['teams_missing_leader'])) {
        return ['success' => false, 'message' => 'Could not create any Level 1 approval records. Check that risks have teams with leaders.'];
    }

    if ($total === 0) {
        return ['success' => false, 'message' => 'Could not create any Level 1 approval records. Check that risks are assigned to teams with leaders.'];
    }

    log_review_cycle_event(
        $cycle_id,
        'level1_approvals_created',
        "Level 1 approvals synced: {$sync['created']} created, {$sync['updated']} reviewer(s) updated across " . count($team_ids) . " team(s)"
    );
    return ['success' => true, 'count' => $total];
}

/***********************************************
 * FUNCTION: CHECK LEVEL 1 GATE                *
 * Returns true if all Level 1 approvals are   *
 * complete (Approved) for the cycle           *
 ***********************************************/
function check_level1_gate($cycle_id) {
    $db = db_open();
    
    // Count pending or rejected Level 1 approvals
    $stmt = $db->prepare("
        SELECT COUNT(*) as pending_count
        FROM review_cycle_risk_approvals
        WHERE review_cycle_id = :cycle_id
        AND approval_level = 1
        AND status != 'Approved'
    ");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    db_close($db);
    
    return (int)$result['pending_count'] === 0;
}

/***********************************************
 * FUNCTION: CREATE LEVEL 2 APPROVAL           *
 * Reviewer = CENTER_DIRECTOR on centers.id   *
 * via rbac_assignments. No admin fallback.    *
 ***********************************************/
function create_level2_approval($cycle_id) {
    $cycle = get_review_cycle($cycle_id);
    if (!$cycle) {
        return ['success' => false, 'message' => 'Cycle not found.'];
    }

    $center_id = (int)($cycle['center_id'] ?? 0);
    if ($center_id <= 0) {
        return ['success' => false, 'message' => 'This cycle has no center assigned. Cannot create Level 2 approval.'];
    }

    $director_id = get_center_director_user_id($center_id);
    if (!$director_id) {
        $center_name = get_center_name_by_id($center_id) ?: "ID {$center_id}";
        return ['success' => false, 'message' => "Center \"{$center_name}\" does not have an assigned Center Director. Assign via User Scope Management."];
    }

    $db = db_open();
    $current_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 1;

    // Level 2 is one record per cycle (risk_id = 0)
    $stmt = $db->prepare("
        INSERT IGNORE INTO review_cycle_risk_approvals
            (review_cycle_id, risk_id, approval_level, reviewer_id, status, created_by)
        VALUES (:cycle_id, 0, 2, :reviewer_id, 'Pending', :created_by)
    ");
    $stmt->bindParam(':cycle_id',    $cycle_id,        PDO::PARAM_INT);
    $stmt->bindParam(':reviewer_id', $director_id,     PDO::PARAM_INT);
    $stmt->bindParam(':created_by',  $current_user_id, PDO::PARAM_INT);
    $stmt->execute();

    db_close($db);
    log_review_cycle_event($cycle_id, 'level2_approval_created', "Created Level 2 approval for Center Director (user {$director_id})");
    return ['success' => true, 'reviewer_id' => $director_id];
}

/***********************************************
 * FUNCTION: PROCESS APPROVAL ACTION           *
 * Handles approve/reject; access via          *
 * rbac_can_approve_cycle (not reviewer_id)    *
 ***********************************************/
function process_approval_action($approval_id, $action, $comment = '') {
    if (!in_array($action, ['Approved', 'Rejected'])) {
        return ['success' => false, 'message' => 'Invalid action.'];
    }

    $db = db_open();

    // Get approval record
    $stmt = $db->prepare("SELECT * FROM review_cycle_risk_approvals WHERE id = :id");
    $stmt->bindParam(':id', $approval_id, PDO::PARAM_INT);
    $stmt->execute();
    $approval = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$approval) {
        db_close($db);
        return ['success' => false, 'message' => 'Approval record not found.'];
    }

    if ($approval['status'] !== 'Pending') {
        db_close($db);
        return ['success' => false, 'message' => 'This approval has already been processed.'];
    }

    $current_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    $approval_level = (int)$approval['approval_level'];

    if (!rbac_can_approve_cycle($current_user_id, $approval, $approval_level)) {
        db_close($db);
        $message = $approval_level === 1
            ? 'You are not authorized to approve this risk (Team Lead role and team scope required).'
            : 'You are not authorized to process this approval (Center Director role and center scope required).';
        return ['success' => false, 'message' => $message];
    }

    $now      = date('Y-m-d H:i:s');
    $cycle_id = (int)$approval['review_cycle_id'];

    // Update approval record
    $stmt = $db->prepare("
        UPDATE review_cycle_risk_approvals
        SET status = :status, comment = :comment, reviewed_at = :now
        WHERE id = :id
    ");
    $stmt->bindParam(':status',  $action,      PDO::PARAM_STR);
    $stmt->bindParam(':comment', $comment,     PDO::PARAM_STR);
    $stmt->bindParam(':now',     $now,         PDO::PARAM_STR);
    $stmt->bindParam(':id',      $approval_id, PDO::PARAM_INT);
    $stmt->execute();

    log_review_cycle_event($cycle_id, 'approval_' . strtolower($action),
        "Level {$approval_level} approval {$action} by user {$current_user_id}" . ($comment ? ": {$comment}" : ''));

    if ($approval_level === 1) {
        if ($action === 'Rejected') {
            // Reject the whole cycle back to Rejected — notify coordinator
            $stmt = $db->prepare("
                UPDATE risk_review_cycles
                SET status = 'Rejected', approval_comment = :comment
                WHERE id = :id
            ");
            $stmt->bindParam(':comment', $comment,  PDO::PARAM_STR);
            $stmt->bindParam(':id',      $cycle_id, PDO::PARAM_INT);
            $stmt->execute();
            log_review_cycle_event($cycle_id, 'level1_rejected', "Cycle rejected at Level 1 by user {$current_user_id}");

            // Notify Risk Coordinator (cycle creator)
            $cycle = get_review_cycle($cycle_id);
            if ($cycle && !empty($cycle['created_by_user_id'])) {
                $stmt = $db->prepare("SELECT email, name FROM user WHERE value = :uid");
                $stmt->bindParam(':uid', $cycle['created_by_user_id'], PDO::PARAM_INT);
                $stmt->execute();
                $coordinator = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($coordinator && !empty($coordinator['email'])) {
                    $subject = "Review Cycle Rejected: " . ($cycle['cycle_name'] ?: 'Cycle #' . $cycle_id);
                    $body = "Dear {$coordinator['name']},\n\nThe review cycle \"{$cycle['cycle_name']}\" has been rejected at Level 1 by the Team Leader.\n\nComment: {$comment}\n\nPlease review and resubmit.";
                    send_email($coordinator['email'], $subject, $body);
                }
            }
        } else {
            // Approved — check if all Level 1 approvals are now done
            if (check_level1_gate($cycle_id)) {
                // Gate passed — create Level 2 and advance cycle
                db_close($db);
                $l2 = create_level2_approval($cycle_id);
                if (!$l2['success']) {
                    return ['success' => false, 'message' => 'All Level 1 approvals complete, but could not create Level 2: ' . $l2['message']];
                }
                $db = db_open();
                $stmt = $db->prepare("
                    UPDATE risk_review_cycles
                    SET status = 'Waiting Level2', current_approval_level = 2
                    WHERE id = :id
                ");
                $stmt->bindParam(':id', $cycle_id, PDO::PARAM_INT);
                $stmt->execute();
                log_review_cycle_event($cycle_id, 'level1_gate_passed', 'All Level 1 approvals complete — moved to Waiting Level2');
            }
        }

    } elseif ($approval_level === 2) {
        if ($action === 'Approved') {
            // Final approval — lock cycle, snapshot
            $stmt = $db->prepare("
                UPDATE risk_review_cycles
                SET status = 'Approved',
                    approved_at = :now,
                    approved_by_user_id = :user_id,
                    approved_by_username = (SELECT username FROM user WHERE value = :user_id2),
                    approved_by_role = 'Center Director',
                    approval_comment = :comment
                WHERE id = :id
            ");
            $stmt->bindParam(':now',     $now,             PDO::PARAM_STR);
            $stmt->bindParam(':user_id', $current_user_id, PDO::PARAM_INT);
            $stmt->bindParam(':user_id2',$current_user_id, PDO::PARAM_INT);
            $stmt->bindParam(':comment', $comment,         PDO::PARAM_STR);
            $stmt->bindParam(':id',      $cycle_id,        PDO::PARAM_INT);
            $stmt->execute();

            db_close($db);
            create_cycle_snapshots($cycle_id);
            log_review_cycle_event($cycle_id, 'final_approved', "Review Cycle approved by Center Director (user {$current_user_id})");
            return ['success' => true, 'message' => 'Review Cycle has been approved. Snapshot created.'];

        } else {
            // Level 2 Rejected — cycle back to Rejected, notify coordinator
            $stmt = $db->prepare("
                UPDATE risk_review_cycles
                SET status = 'Rejected', approval_comment = :comment
                WHERE id = :id
            ");
            $stmt->bindParam(':comment', $comment,  PDO::PARAM_STR);
            $stmt->bindParam(':id',      $cycle_id, PDO::PARAM_INT);
            $stmt->execute();
            log_review_cycle_event($cycle_id, 'level2_rejected', "Cycle rejected at Level 2 by user {$current_user_id}");

            // Notify Risk Coordinator
            $cycle = get_review_cycle($cycle_id);
            if ($cycle && !empty($cycle['created_by_user_id'])) {
                $stmt = $db->prepare("SELECT email, name FROM user WHERE value = :uid");
                $stmt->bindParam(':uid', $cycle['created_by_user_id'], PDO::PARAM_INT);
                $stmt->execute();
                $coordinator = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($coordinator && !empty($coordinator['email'])) {
                    $subject = "Review Cycle Rejected: " . ($cycle['cycle_name'] ?: 'Cycle #' . $cycle_id);
                    $body = "Dear {$coordinator['name']},\n\nThe review cycle \"{$cycle['cycle_name']}\" has been rejected at Level 2 by the Center Director.\n\nComment: {$comment}\n\nPlease review and resubmit.";
                    send_email($coordinator['email'], $subject, $body);
                }
            }
        }
    }

    db_close($db);
    return ['success' => true, 'message' => 'Approval processed successfully.'];
}

/***********************************************
 * FUNCTION: PROCESS BULK LEVEL 1 APPROVALS    *
 * Approve or reject multiple risks at once    *
 ***********************************************/
function process_bulk_level1_approvals($cycle_id, $approval_ids, $action, $comment = '') {
    if (!in_array($action, ['Approved', 'Rejected'], true)) {
        return ['success' => false, 'message' => 'Invalid action.'];
    }

    $approval_ids = array_values(array_unique(array_filter(array_map('intval', (array)$approval_ids))));
    if (empty($approval_ids)) {
        return ['success' => false, 'message' => 'No approvals selected.'];
    }

    $cycle_id = (int)$cycle_id;
    $cycle = get_review_cycle($cycle_id);
    if (!$cycle) {
        return ['success' => false, 'message' => 'Review cycle not found.'];
    }
    if ($cycle['status'] !== 'Level1 Reviewing') {
        return ['success' => false, 'message' => 'Bulk actions are only available during Level 1 review.'];
    }

    if ($action === 'Rejected' && trim($comment) === '') {
        return ['success' => false, 'message' => 'Comment is required for rejection.'];
    }

    $current_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    $db = db_open();

    $placeholders = implode(',', array_fill(0, count($approval_ids), '?'));
    $params = $approval_ids;
    $params[] = $cycle_id;

    $stmt = $db->prepare("
        SELECT a.*, r.team_id AS risk_team_id, r.center_id AS risk_center_id
        FROM review_cycle_risk_approvals a
        INNER JOIN risks r ON r.id = a.risk_id
        WHERE a.id IN ({$placeholders})
          AND a.review_cycle_id = ?
          AND a.approval_level = 1
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $valid = [];
    foreach ($rows as $approval) {
        if ($approval['status'] !== 'Pending') {
            continue;
        }
        if (!rbac_can_approve_cycle($current_user_id, $approval, 1)) {
            continue;
        }
        $valid[(int)$approval['id']] = $approval;
    }

    if (empty($valid)) {
        db_close($db);
        return ['success' => false, 'message' => 'No valid pending approvals selected for your account.'];
    }

    $now = date('Y-m-d H:i:s');
    $processed = 0;

    $update = $db->prepare("
        UPDATE review_cycle_risk_approvals
        SET status = :status, comment = :comment, reviewed_at = :now
        WHERE id = :id AND status = 'Pending'
    ");

    foreach ($valid as $approval_id => $approval) {
        $update->bindValue(':status', $action, PDO::PARAM_STR);
        $update->bindValue(':comment', $comment, PDO::PARAM_STR);
        $update->bindValue(':now', $now, PDO::PARAM_STR);
        $update->bindValue(':id', $approval_id, PDO::PARAM_INT);
        $update->execute();
        if ($update->rowCount() > 0) {
            $processed++;
            log_review_cycle_event(
                $cycle_id,
                'approval_' . strtolower($action),
                "Level 1 bulk approval {$action} for risk {$approval['risk_id']} by user {$current_user_id}"
                    . ($comment ? ": {$comment}" : '')
            );
        }
    }

    if ($processed === 0) {
        db_close($db);
        return ['success' => false, 'message' => 'Could not process the selected approvals. They may have already been reviewed.'];
    }

    if ($action === 'Rejected') {
        $stmt = $db->prepare("
            UPDATE risk_review_cycles
            SET status = 'Rejected', approval_comment = :comment
            WHERE id = :id
        ");
        $stmt->bindValue(':comment', $comment, PDO::PARAM_STR);
        $stmt->bindValue(':id', $cycle_id, PDO::PARAM_INT);
        $stmt->execute();
        log_review_cycle_event($cycle_id, 'level1_rejected', "Cycle rejected at Level 1 (bulk) by user {$current_user_id}");

        if (!empty($cycle['created_by_user_id'])) {
            $stmt = $db->prepare("SELECT email, name FROM user WHERE value = :uid");
            $stmt->bindValue(':uid', (int)$cycle['created_by_user_id'], PDO::PARAM_INT);
            $stmt->execute();
            $coordinator = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($coordinator && !empty($coordinator['email'])) {
                $subject = "Review Cycle Rejected: " . ($cycle['cycle_name'] ?: 'Cycle #' . $cycle_id);
                $body = "Dear {$coordinator['name']},\n\nThe review cycle \"{$cycle['cycle_name']}\" has been rejected at Level 1 by the Team Leader.\n\nComment: {$comment}\n\nPlease review and resubmit.";
                send_email($coordinator['email'], $subject, $body);
            }
        }

        db_close($db);
        $label = $action === 'Approved' ? 'approved' : 'rejected';
        return [
            'success' => true,
            'message' => "{$processed} risk(s) {$label}. The review cycle has been rejected.",
        ];
    }

    db_close($db);

    if (check_level1_gate($cycle_id)) {
        $l2 = create_level2_approval($cycle_id);
        if (!$l2['success']) {
            return [
                'success' => false,
                'message' => "Approved {$processed} risk(s), but could not advance to Level 2: " . $l2['message'],
            ];
        }
        $db = db_open();
        $stmt = $db->prepare("
            UPDATE risk_review_cycles
            SET status = 'Waiting Level2', current_approval_level = 2
            WHERE id = :id
        ");
        $stmt->bindValue(':id', $cycle_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
        log_review_cycle_event($cycle_id, 'level1_gate_passed', 'All Level 1 approvals complete — moved to Waiting Level2');

        return [
            'success' => true,
            'message' => "{$processed} risk(s) approved. All Level 1 reviews are complete — cycle advanced to Level 2.",
        ];
    }

    return [
        'success' => true,
        'message' => "{$processed} risk(s) approved successfully.",
    ];
}

/***********************************************
 * FUNCTION: GET CYCLE APPROVAL SUMMARY        *
 * Returns all approval records for a cycle    *
 * grouped by level                            *
 ***********************************************/
function get_cycle_approval_summary($cycle_id) {
    $db = db_open();
    
    $stmt = $db->prepare("
        SELECT 
            a.*,
            u.name AS reviewer_name,
            u.username AS reviewer_username,
            r.subject AS risk_subject,
            r.risk_code,
            r.team_id AS risk_team_id,
            t.name AS risk_team_name
        FROM review_cycle_risk_approvals a
        LEFT JOIN user u ON a.reviewer_id = u.value
        LEFT JOIN risks r ON a.risk_id = r.id
        LEFT JOIN team t ON r.team_id = t.value
        WHERE a.review_cycle_id = :cycle_id
        ORDER BY a.approval_level, a.risk_id, a.created_at
    ");
    $stmt->bindParam(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->execute();
    $all = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    db_close($db);
    
    $level1 = [];
    $level2 = [];
    foreach ($all as $row) {
        if ((int)$row['approval_level'] === 1) {
            $level1[] = $row;
        } else {
            $level2[] = $row;
        }
    }
    
    $level1_total = count($level1);
    $level1_approved = 0;
    $level1_rejected = 0;
    $level1_pending = 0;
    foreach ($level1 as $a) {
        if ($a['status'] === 'Approved') $level1_approved++;
        elseif ($a['status'] === 'Rejected') $level1_rejected++;
        else $level1_pending++;
    }
    
    return [
        'level1' => $level1,
        'level2' => $level2,
        'level1_total' => $level1_total,
        'level1_approved' => $level1_approved,
        'level1_rejected' => $level1_rejected,
        'level1_pending' => $level1_pending,
        'level1_complete' => ($level1_total > 0 && $level1_pending === 0 && $level1_rejected === 0),
    ];
}

/***********************************************
 * FUNCTION: USER IS REVIEWER ON CYCLE         *
 * Any approval row (any status) with reviewer_id
 ***********************************************/
function review_cycle_user_is_reviewer($user_id, $cycle_id) {
    $user_id = (int)$user_id;
    $cycle_id = (int)$cycle_id;

    if ($user_id <= 0 || $cycle_id <= 0) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM review_cycle_risk_approvals
        WHERE review_cycle_id = :cycle_id
          AND reviewer_id = :user_id
    ");
    $stmt->bindValue(':cycle_id', $cycle_id, PDO::PARAM_INT);
    $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $count = (int)$stmt->fetchColumn();
    db_close($db);

    return $count > 0;
}

/***********************************************
 * FUNCTION: USER HAS RBAC VIEW SCOPE ON CYCLE *
 * CENTER_DIRECTOR: cycle.center_id matches      *
 * DH/COORDINATOR: cycle risks in user teams   *
 ***********************************************/
function review_cycle_user_has_rbac_view_scope($user_id, $cycle) {
    $user_id = (int)$user_id;
    if ($user_id <= 0 || empty($cycle) || !is_array($cycle)) {
        return false;
    }

    if (!function_exists('get_user_assignments')) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
    }

    $assignments = get_user_assignments($user_id);
    if (empty($assignments)) {
        return false;
    }

    $cycle_id = (int)($cycle['id'] ?? 0);
    $cycle_center_id = (int)($cycle['center_id'] ?? 0);
    $cycle_team_ids = array_map('intval', get_distinct_team_ids_for_cycle($cycle_id));

    foreach ($assignments as $assignment) {
        if ($assignment['role'] === 'GLOBAL_ADMIN' && $assignment['scope_type'] === 'GLOBAL') {
            return true;
        }

        if ($assignment['role'] === 'CENTER_DIRECTOR'
            && $assignment['scope_type'] === 'CENTER'
            && $cycle_center_id > 0
            && (int)($assignment['center_id'] ?? 0) === $cycle_center_id) {
            return true;
        }

        if (rbac_scope_is_team_operational_assignment($assignment)
            && !empty($cycle_team_ids)) {
            $team_id = (int)($assignment['team_id'] ?? 0);
            if ($team_id > 0 && in_array($team_id, $cycle_team_ids, true)) {
                return true;
            }
        }
    }

    return false;
}

/***********************************************
 * FUNCTION: USER CAN VIEW REVIEW CYCLE        *
 * Combines creator, reviewer, RBAC scope,     *
 * optional legacy permission (compat mode)    *
 ***********************************************/
function review_cycle_user_can_view($user_id, $cycle) {
    $user_id = (int)$user_id;
    $cycle_id = (int)($cycle['id'] ?? 0);

    if ($user_id <= 0 || $cycle_id <= 0) {
        return false;
    }

    if (!function_exists('rbac_sidebar_is_system_admin')) {
        require_once(realpath(__DIR__ . '/sidebar_visibility.php'));
    }
    if (rbac_sidebar_is_system_admin($user_id)) {
        return true;
    }

    if ((int)($cycle['created_by_user_id'] ?? 0) === $user_id) {
        return true;
    }

    if (review_cycle_user_is_reviewer($user_id, $cycle_id)) {
        return true;
    }

    if (review_cycle_user_has_rbac_view_scope($user_id, $cycle)) {
        return true;
    }

    return false;
}

/***********************************************
 * FUNCTION: GET PENDING APPROVALS FOR USER    *
 * Returns approvals pending for current user  *
 ***********************************************/
function get_pending_approvals_for_user($user_id = null) {
    if ($user_id === null) {
        $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    }
    
    $db = db_open();
    
    $stmt = $db->prepare("
        SELECT 
            a.*,
            rc.cycle_name,
            rc.center_name,
            rc.year,
            r.subject AS risk_subject,
            r.id AS risk_display_id
        FROM review_cycle_risk_approvals a
        INNER JOIN risk_review_cycles rc ON a.review_cycle_id = rc.id
        LEFT JOIN risks r ON a.risk_id = r.id
        WHERE a.reviewer_id = :user_id
        AND a.status = 'Pending'
        ORDER BY a.approval_level, a.created_at
    ");
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    db_close($db);
    
    return $results;
}

?>
