<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
     * License, v. 2.0. If a copy of the MPL was not distributed with this
     * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    /**
     * Central guard: vendor_risk_items may only be mutated when lifecycle allows item edit.
     * Approved / Pending_Approval / Signed / Rejected are never editable.
     */

    require_once(realpath(__DIR__ . '/vrm_assessment_lifecycle.php'));

    /**
     * @return bool true when status is Draft, Assigned, or Under_Review
     */
    function is_assessment_editable(mysqli $db, int $assessment_id): bool
    {
        if ($assessment_id <= 0) {
            return false;
        }
        $stmt = mysqli_prepare($db, 'SELECT `status` FROM vendor_risk_assessments WHERE id = ? LIMIT 1');
        if ($stmt === false) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
        if (!$row) {
            return false;
        }
        $st = (string) ($row['status'] ?? '');

        if (vrm_assessment_is_locked_status($st) || vrm_assessment_is_approved_or_later($st)) {
            return false;
        }

        return vrm_assessment_status_allows_item_edit($st);
    }

    /**
     * @return non-empty-string|null error message when not editable, null if OK
     */
    function vrm_risk_items_assessment_edit_guard_message(mysqli $db, int $assessment_id): ?string
    {
        if (!is_assessment_editable($db, $assessment_id)) {
            return 'This assessment is not editable';
        }

        if (!function_exists('rbac_can_edit_vrm_assessment')) {
            require_once(realpath(__DIR__ . '/vrm_rbac.php'));
        }

        $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
        $ctx = vrm_assessment_load_context($db, $assessment_id);
        if ($ctx === null) {
            return 'Assessment not found';
        }
        if (!rbac_can_edit_vrm_assessment($user_id, $ctx)) {
            return 'You do not have permission to edit this assessment';
        }

        return null;
    }

    /**
     * @return int|null assessment_id for a risk row, or null if missing
     */
    function vrm_risk_item_assessment_id(mysqli $db, int $risk_item_id): ?int
    {
        if ($risk_item_id <= 0) {
            return null;
        }
        $stmt = mysqli_prepare($db, 'SELECT assessment_id FROM vendor_risk_items WHERE id = ? LIMIT 1');
        if ($stmt === false) {
            return null;
        }
        mysqli_stmt_bind_param($stmt, 'i', $risk_item_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
        if (!$row || !isset($row['assessment_id'])) {
            return null;
        }

        return (int) $row['assessment_id'];
    }
