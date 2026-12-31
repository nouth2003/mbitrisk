<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once realpath(__DIR__ . '/require_admin.php');
require_once realpath(__DIR__ . '/../includes/org_structure.php');

global $lang, $escaper;

require_once realpath(__DIR__ . '/../includes/renderutils.php');
render_header_and_sidebar(
    [],
    ['check_admin' => true],
    $lang['ApprovalTeamLeaders'] ?? 'Risk Approval Team Leaders',
    'Configure',
    'ApprovalTeamLeaders'
);

$assignments = org_structure_list_team_leader_assignments();
$missing = org_structure_teams_missing_leaders();
?>
<div class="card-body border my-2">
    <h4><?= $escaper->escapeHtml($lang['ApprovalTeamLeaders'] ?? 'Risk Approval Team Leaders'); ?></h4>
    <p class="text-muted">
        <?= $escaper->escapeHtml($lang['ApprovalTeamLeadersOrgHelp'] ?? 'Team leaders are managed in the organizational structure (RBAC). Approval uses TEAM_LEAD role scopes — not a separate duplicate list.'); ?>
    </p>
    <p>
        <a href="access_control_management.php" class="btn btn-outline-primary btn-sm">
            <?= $escaper->escapeHtml($lang['UserScopeManagement'] ?? 'User Role & Scope Management'); ?>
        </a>
    </p>

    <?php if (!empty($missing)): ?>
    <div class="alert alert-warning">
        <strong><?= $escaper->escapeHtml($lang['ApprovalTeamLeadersTeamsMissing'] ?? 'Teams without a configured leader:'); ?></strong>
        <ul class="mb-0">
            <?php foreach ($missing as $team_row): ?>
            <li><?= $escaper->escapeHtml((string)($team_row['team_name'] ?? 'Team #' . (int)$team_row['team_id'])) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <div class="table-responsive">
        <table class="table table-striped table-bordered">
            <thead>
                <tr>
                    <th><?= $escaper->escapeHtml($lang['Team'] ?? 'Team'); ?></th>
                    <th><?= $escaper->escapeHtml($lang['User'] ?? 'User'); ?></th>
                    <th><?= $escaper->escapeHtml($lang['ApprovalTeamLeadersSource'] ?? 'Source'); ?></th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($assignments)): ?>
                <tr><td colspan="3" class="text-muted"><?= $escaper->escapeHtml($lang['ApprovalTeamLeadersNoAssignments'] ?? 'No team leaders configured in organizational structure.'); ?></td></tr>
            <?php else: ?>
                <?php foreach ($assignments as $row): ?>
                <tr>
                    <td><?= $escaper->escapeHtml((string)($row['team_name'] ?? $row['team_id'])) ?></td>
                    <td><?= $escaper->escapeHtml((string)($row['user_name'] ?? 'User #' . (int)$row['user_id'])) ?></td>
                    <td><?= $escaper->escapeHtml(strtoupper((string)($row['source'] ?? 'rbac'))) ?></td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
render_footer();
