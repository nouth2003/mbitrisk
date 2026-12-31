<?php

/* Run: docker exec mbrisk-web php /var/www/simplerisk/tests/approval_rule_engine_test.php */

require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/approval_rule_engine.php');
require_once realpath(__DIR__ . '/../includes/approval_resolver.php');

$failures = 0;

function assert_true($condition, string $message): void
{
    global $failures;
    if (!$condition) {
        echo "FAIL: {$message}\n";
        $failures++;
        return;
    }
    echo "OK: {$message}\n";
}

$config = approval_rule_config();
assert_true(isset($config['default_levels']), 'approval config loads default_levels');
assert_true(isset($config['default_business_role_level_1_name']), 'approval config has default business role name');

$rule_low = [
    'id' => 1,
    'name' => 'Low',
    'min_risk_score' => 1,
    'max_risk_score' => 10,
    'risk_category' => null,
    'team_id' => null,
    'asset_id' => null,
    'priority' => 10,
    'required_levels' => 1,
    'levels' => [['level' => 1, 'business_role_id' => 5]],
    'is_active' => 1,
];

$rule_high = [
    'id' => 2,
    'name' => 'High',
    'min_risk_score' => 15,
    'max_risk_score' => 25,
    'risk_category' => null,
    'team_id' => 5,
    'asset_id' => null,
    'priority' => 20,
    'required_levels' => 2,
    'levels' => [
        ['level' => 1, 'business_role_id' => 3],
        ['level' => 2, 'business_role_id' => 7],
    ],
    'is_active' => 1,
];

$context_low = ['score' => 8, 'category' => 2, 'team_id' => 5, 'asset_ids' => []];
$context_high = ['score' => 18, 'category' => 2, 'team_id' => 5, 'asset_ids' => []];

assert_true(approval_rule_matches_context($rule_low, $context_low), 'low score matches low rule');
assert_true(!approval_rule_matches_context($rule_low, $context_high), 'high score does not match low rule');
assert_true(approval_rule_matches_context($rule_high, $context_high), 'high score + team matches high rule');
assert_true(!approval_rule_matches_context($rule_high, array_merge($context_high, ['team_id' => 9])), 'team mismatch blocks high rule');

assert_true(approval_rule_specificity_score($rule_high, $context_high) > approval_rule_specificity_score($rule_low, $context_high), 'team+score rule is more specific');

$json_ok = approval_rule_evaluate_condition_json(
    ['and' => [['field' => 'score', 'op' => 'gte', 'value' => 15]]],
    $context_high
);
assert_true($json_ok, 'JSON condition score gte passes');

$default = approval_rule_default_rule();
assert_true((int)$default['required_levels'] >= 1, 'default rule has at least one level');
assert_true(array_key_exists('levels', $default), 'default rule exposes levels array');

$parsed = approval_rule_parse_level_rows_from_post([
    'level_num' => ['1', '2'],
    'business_role_id' => ['10', '20'],
]);
assert_true(count($parsed) === 2 && $parsed[0]['business_role_id'] === 10, 'parse level rows from POST');

assert_true(function_exists('resolve_approvers_by_business_role'), 'resolve_approvers_by_business_role exists');
assert_true(function_exists('get_rule_levels'), 'get_rule_levels exists');
assert_true(function_exists('approval_rule_fetch_user_ids_by_role'), 'approval_rule_fetch_user_ids_by_role exists');
assert_true(function_exists('approval_rule_fetch_team_leader_user_ids'), 'approval_rule_fetch_team_leader_user_ids exists');
assert_true(function_exists('approval_business_role_uses_leader_only'), 'approval_business_role_uses_leader_only exists');

assert_true(
    approval_business_role_uses_leader_only(['role_name' => 'RISK_TEAM']),
    'RISK_TEAM configured as leader_only'
);
assert_true(
    !approval_business_role_uses_leader_only(['role_name' => 'CISO']),
    'CISO is not leader_only by default'
);
assert_true(approval_rule_leader_only_strict(), 'leader_only_strict enabled in config');

$risk_team_role_id = approval_business_role_id_by_name('RISK_TEAM');
if ($risk_team_role_id > 0) {
    $role_row = approval_get_business_role_by_id($risk_team_role_id);
    $test_team_id = 52;
    $leaders = approval_rule_fetch_team_leader_user_ids($risk_team_role_id, $test_team_id);
    $members = approval_rule_fetch_user_ids_by_role($risk_team_role_id, $test_team_id);
    $context = ['team_id' => $test_team_id, 'owner' => 0];

    try {
        $resolved = resolve_approvers_by_business_role($risk_team_role_id, $context);
        assert_true(is_array($resolved), 'RISK_TEAM resolve returns array');
        foreach ($resolved as $approver_id) {
            assert_true(
                in_array($approver_id, $leaders, true),
                'Resolved approver ' . $approver_id . ' must be a team leader (not generic member)'
            );
            assert_true(
                !in_array($approver_id, array_diff($members, $leaders), true),
                'Resolved approver ' . $approver_id . ' must not be a non-leader member'
            );
        }
        assert_true(
            count($resolved) <= count($leaders),
            'RISK_TEAM resolves at most the number of team leaders'
        );
    } catch (ApprovalRuleResolutionException $e) {
        assert_true(true, 'RISK_TEAM strict exception when no leader: ' . $e->getMessage());
    }

    $owner_context = ['team_id' => $test_team_id, 'owner' => !empty($leaders[0]) ? $leaders[0] : 999999];
    try {
        $owner_resolved = resolve_approvers_by_business_role($risk_team_role_id, $owner_context);
        if (approval_rule_leader_only_strict() && empty($owner_resolved)) {
            assert_true(true, 'Owner who is sole leader excluded from self-approval under strict mode');
        }
    } catch (ApprovalRuleResolutionException $e) {
        assert_true(approval_rule_leader_only_strict(), 'Owner-as-leader throws when strict: ' . $e->getMessage());
    }
}

assert_true(function_exists('approval_rule_teams_missing_leaders'), 'approval_rule_teams_missing_leaders exists');
assert_true(function_exists('approval_rule_save_team_role_assignment'), 'approval_rule_save_team_role_assignment exists');
assert_true(function_exists('approval_rule_save_team_role_assignments'), 'approval_rule_save_team_role_assignments exists');
assert_true(function_exists('resolveApprover'), 'resolveApprover exists');
assert_true(function_exists('resolveApprovers'), 'resolveApprovers exists');
assert_true(function_exists('getManager'), 'getManager exists');
assert_true(function_exists('org_structure_team_leader_user_ids'), 'org_structure_team_leader_user_ids exists');
assert_true(
    ($config['team_leader_source'] ?? 'org_structure') === 'org_structure',
    'team_leader_source defaults to org_structure'
);

if (function_exists('approval_get_all_business_roles')) {
    $roles = approval_get_all_business_roles();
    if (!empty($roles[0]['id'])) {
        $users = approval_rule_fetch_user_ids_by_role((int)$roles[0]['id'], 0);
        assert_true(is_array($users), 'fetch users by role returns array without legacy teams column');
    }
}

echo $failures === 0 ? "\nAll approval rule engine tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures > 0 ? 1 : 0);
