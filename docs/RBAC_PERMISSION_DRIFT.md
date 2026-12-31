# RBAC Permission Drift Report

**Generated:** 2026-05-25T11:35:50+07:00

## Summary

| Metric | Count |
|--------|------:|
| db permission count | 120 |
| code permission refs | 88 |
| unused in code | 75 |
| missing in db | 36 |
| dead assigned to roles | 72 |
| never assigned | 3 |
| unmapped mutating apis | 0 |
| critical missing | Array |
| critical missing count | 0 |

## Permissions in DB but not referenced in code

- `add_new_frameworks`
- `admin.permissions`
- `admin.users`
- `ai_access`
- `approve_risk`
- `asset.update`
- `asset.view`
- `assign_user`
- `comment_compliance`
- `define_tests`
- `delete_controls`
- `delete_frameworks`
- `delete_tests`
- `edit_tests`
- `governance.audit`
- `governance.edit`
- `governance.manage`
- `governance.reports`
- `governance.review_cycles`
- `governance.view`
- `modify_audits`
- `reporting.view`
- `review_cycle.create`
- `review_cycle.delete`
- `review_cycle.monitor`
- `review_cycle.update`
- `review_cycle.view`
- `review_cycle_delete`
- `review_high`
- `review_insignificant`
- `review_low`
- `review_medium`
- `review_risk`
- `review_risks`
- `review_veryhigh`
- `risk.approve`
- `risk.approve.level1`
- `risk.approve.level2`
- `risk.assign`
- `risk.create`
- `risk.dashboard`
- `risk.delete`
- `risk.edit`
- `risk.export`
- `risk.import`
- `risk.list`
- `risk.review`
- `risk.submit`
- `risk.view`
- `risk_execution`
- `risk_execution_limited`
- `risk_governance`
- `system.admin`
- `third_party_risk.approve.l1`
- `third_party_risk.approve.l2`
- `third_party_risk.create`
- `third_party_risk.delete`
- `third_party_risk.update`
- `third_party_risk.view`
- `view_all_risk`
- `view_risk`
- `view_team`
- `vrm.assessment.approve_l1`
- `vrm.assessment.approve_l2`
- `vrm.assessment.create`
- `vrm.assessment.edit`
- `vrm.assessment.reject`
- `vrm.assessment.submit`
- `vrm_assessment_approve_level1`
- `vrm_assessment_approve_level2`
- `vrm_assessment_create`
- `vrm_assessment_edit`
- `vrm_assessment_reject`
- `vrm_assessment_submit`
- `vrm_assessment_view`

## Permission keys used in code but missing from DB catalog

- `#submit_test_result`
- `): void
{
    if (vrm_user_can_access_vendor($db, $user_id, $vendor_id)) {
        return;
    }

    vrm_log_unauthorized_access($action .`
- `);

            $autoload = realpath(__DIR__ .`
- `);

            $editGuardBulk = vrm_risk_items_assessment_edit_guard_message($db, $assessmentId);
            if ($editGuardBulk !== null) {
                echo json_encode([`
- `);

    $item_team = (int)($row[`
- `);

    render_header_and_sidebar([`
- `);
                if ((int)($existing[`
- `);
            $assessmentName = $_POST[`
- `);
            $chain = vrm_get_approval_chain($assessment);
            $level = vrm_resolve_approval_level($approvalLevelRaw, $chain);
            if ($level <= 0) {
                $level = VRM_APPROVAL_LEVEL_TEAM_LEAD;
            }
            if ($level !== VRM_APPROVAL_LEVEL_TEAM_LEAD) {
                echo json_encode([`
- `);
            $chk = vrm_assessment_all_risk_items_complete_for_submit($db, $assessmentId);
            if (!$chk[`
- `);
            $name = vrm_sanitize_string($_POST[`
- `);
            $old_stmt = mysqli_prepare($db,`
- `);
            $payload = vrm_approval_chain_ui_payload($currentUserId, $assessment, $db);
            $payload[`
- `);
            $query =`
- `);
            $query = vrm_assessment_list_select_sql($db) .`
- `);
            $title = $_POST[`
- `);
            echo json_encode([`
- `);
            if (vrm_assessment_approval_schema_v2($db)) {
                $query =`
- `);
            unset($existing[`
- `);
            vrm_augment_vendor_risk_item_row_scores($riskItem);
            vrm_augment_risk_item_display_fields($riskItem);
            $riskItem[`
- `);
            vrm_ensure_assessment_risk_codes($db, $assessmentId);
            $riskItems = [];
            $query =`
- `);
            vrm_ensure_assessment_risk_codes($db, $assessmentId);
            $riskItems = [];
            [$fragSelect, $fragJoin] = vrm_risk_items_template_display_sql_fragments($db);
            $query =`
- `);
        $riskScoreSql = vrm_sql_norm10_score_zero_if_null(`
- `=>`
- `access`
- `bad`
- `error`
- `im_edit_incidents`
- `im_incidents`
- `im_submit_incidents`
- `message`
- `name`
- `permission`
- `rbac_api_require_`
- `rbac_can(`
- `transition_blocked`

## Assigned to roles but never checked in code (dead assignment)

- `add_new_frameworks`
- `admin.permissions`
- `admin.users`
- `ai_access`
- `asset.update`
- `asset.view`
- `assign_user`
- `comment_compliance`
- `define_tests`
- `delete_controls`
- `delete_frameworks`
- `delete_tests`
- `edit_tests`
- `governance.audit`
- `governance.edit`
- `governance.manage`
- `governance.reports`
- `governance.review_cycles`
- `governance.view`
- `modify_audits`
- `reporting.view`
- `review_cycle.create`
- `review_cycle.delete`
- `review_cycle.monitor`
- `review_cycle.update`
- `review_cycle.view`
- `review_cycle_delete`
- `review_high`
- `review_insignificant`
- `review_low`
- `review_medium`
- `review_risk`
- `review_risks`
- `review_veryhigh`
- `risk.approve.level1`
- `risk.approve.level2`
- `risk.assign`
- `risk.create`
- `risk.dashboard`
- `risk.delete`
- `risk.edit`
- `risk.export`
- `risk.import`
- `risk.list`
- `risk.review`
- `risk.submit`
- `risk.view`
- `risk_execution`
- `risk_execution_limited`
- `risk_governance`
- `system.admin`
- `third_party_risk.approve.l1`
- `third_party_risk.approve.l2`
- `third_party_risk.create`
- `third_party_risk.delete`
- `third_party_risk.update`
- `third_party_risk.view`
- `view_risk`
- `view_team`
- `vrm.assessment.approve_l1`
- `vrm.assessment.approve_l2`
- `vrm.assessment.create`
- `vrm.assessment.edit`
- `vrm.assessment.reject`
- `vrm.assessment.submit`
- `vrm_assessment_approve_level1`
- `vrm_assessment_approve_level2`
- `vrm_assessment_create`
- `vrm_assessment_edit`
- `vrm_assessment_reject`
- `vrm_assessment_submit`
- `vrm_assessment_view`

## In permissions table, never on any role

- `approve_risk` — Approve Risks
- `risk.approve` — Risk Approve
- `view_all_risk` — View All Risk (alias)

## Unmapped mutating API routes (coverage scanner)

_None._

