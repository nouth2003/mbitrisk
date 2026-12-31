<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Default approval configuration when no rule matches.
 * business_role_id values reference user_business_roles.value (Business Role Management).
 */
return [
    'default_levels' => 1,
    'default_business_role_level_1' => null,
    'default_business_role_level_2' => null,
    'default_business_role_level_1_name' => 'Risk Manager',
    'default_business_role_level_2_name' => 'CISO',
    'sync_mgmt_reviewed_on_complete' => true,
    'max_configurable_levels' => 5,
    'risk_owner_role_name' => 'Risk Owner',
    /**
     * Per business role name (user_business_roles.name): how approvers are resolved.
     * leader_only = only team leader(s) for the risk's team_id (not all role members).
     */
    'role_resolution' => [
        'RISK_TEAM' => 'leader_only',
    ],
    'leader_only_requires_team' => true,
    'leader_only_strict' => true,
    /** When strict and no leader: allow member fallback (dev only — keep false in production). */
    'leader_only_allow_member_fallback' => false,
    /** Multiple co-leaders per team may all approve (any one satisfies level). */
    'leader_only_allow_co_leaders' => true,
    /**
     * Team leader source for leader_only roles.
     * org_structure = role_scopes TEAM_LEAD (access_control_management.php).
     * assignments = legacy user_business_role_team_assignments override (discouraged).
     */
    'team_leader_source' => 'org_structure',
];
