<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Approval resolver — logic layer on top of org_structure + approval_rule_engine.
 *
 * Organizational structure (teams / role_scopes) is consulted first.
 * Approval rules are used when org data cannot resolve an approver.
 */

require_once realpath(__DIR__ . '/org_structure.php');
require_once realpath(__DIR__ . '/approval_rule_engine.php');

/**
 * Team-leader approvers from organizational structure only (no approval-rule fallback).
 *
 * @return int[]
 * @throws ApprovalRuleResolutionException
 */
function resolveTeamLeaderApprovers($risk_id): array
{
    $context = approval_rule_normalize_risk_context($risk_id);
    $team_id = (int)($context['team_id'] ?? 0);
    $owner = (int)($context['owner'] ?? 0);

    $user_ids = org_structure_team_leader_user_ids($team_id);
    if ($owner > 0) {
        $user_ids = array_values(array_filter(
            $user_ids,
            static fn(int $uid): bool => $uid !== $owner
        ));
    }

    $risk_team_role_id = approval_business_role_id_by_name('RISK_TEAM');
    $role_row = $risk_team_role_id > 0 ? approval_get_business_role_by_id($risk_team_role_id) : null;
    if ($role_row !== null) {
        return approval_rule_finalize_leader_only_approvers($role_row, $context, $user_ids);
    }

    return $user_ids;
}

/**
 * Non–team-leader approvers from configured approval rules (skips leader_only levels).
 *
 * @return int[]
 */
function approval_resolver_rule_fallback_approvers($risk_id): array
{
    $context = approval_rule_normalize_risk_context($risk_id);
    if (empty($context)) {
        return [];
    }

    $display_id = (int)($context['display_id'] ?? 0);
    $rule = get_applicable_approval_rule($context['raw'] ?? ($display_id > 0 ? $display_id : $risk_id));
    if (!$rule) {
        $rule = approval_rule_default_rule();
    }

    foreach (get_rule_levels($rule) as $level_row) {
        $business_role_id = (int)($level_row['business_role_id'] ?? 0);
        if ($business_role_id <= 0) {
            continue;
        }

        $role_row = approval_get_business_role_by_id($business_role_id);
        if ($role_row !== null && approval_business_role_uses_leader_only($role_row)) {
            continue;
        }

        try {
            $approvers = resolve_approvers_by_business_role($business_role_id, $context);
        } catch (ApprovalRuleResolutionException $e) {
            continue;
        }

        if (!empty($approvers)) {
            return $approvers;
        }
    }

    return [];
}

/**
 * All approvers for a risk: org team leaders first, then approval-rule fallback.
 *
 * @return int[]
 */
function resolveApprovers($risk_id): array
{
    try {
        $leaders = resolveTeamLeaderApprovers($risk_id);
        if (!empty($leaders)) {
            return $leaders;
        }
    } catch (ApprovalRuleResolutionException $e) {
        // Strict leader_only with no org leader — try rule fallback below.
    }

    return approval_resolver_rule_fallback_approvers($risk_id);
}

/**
 * Primary approver for a risk (first resolved user id).
 */
function resolveApprover($risk_id): int
{
    $approvers = resolveApprovers($risk_id);

    return $approvers[0] ?? 0;
}
