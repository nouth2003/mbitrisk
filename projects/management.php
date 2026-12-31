<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    /**
     * Project Management — administrative/user-facing entry point for the
     * canonical Project entity (Phases 1–9).
     *
     * Uses the existing canonical Project domain, API/service layer, RBAC and
     * project scope model. No parallel project domain. The Security Gate is the
     * authoritative lifecycle path; lifecycle is displayed read-only here.
     */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    render_header_and_sidebar(['blockUI', 'selectize', 'datatables', 'multiselect'], []);

    require_once(realpath(__DIR__ . '/../includes/functions.php'));
    require_once(realpath(__DIR__ . '/../includes/rbac_unified.php'));
    require_once(realpath(__DIR__ . '/../includes/project_security.php'));
    require_once(realpath(__DIR__ . '/../includes/project_intake.php'));

    $uid = (int) ($_SESSION['uid'] ?? 0);

    // Local translation helper — falls back to the English text when a key is
    // not yet present in the active language file.
    $lang = (isset($lang) && is_array($lang)) ? $lang : [];
    $t = static function (string $key, string $fallback = '') use ($lang): string {
        return isset($lang[$key]) && $lang[$key] !== '' ? (string) $lang[$key] : $fallback;
    };

    // Canonical RBAC gate (project.view).
    if ($uid <= 0 || !rbac_can($uid, 'project.view')) {
        set_alert(true, "bad", $t('ProjectUINoPermissionView', 'You do not have permission to view projects.'));
        refresh('../index.php');
    }

    $canCreate = rbac_can($uid, 'project.create');
    $canUpdate = rbac_can($uid, 'project.update');
    $canDelete = rbac_can($uid, 'project.delete');

    // ---- Scope-aware option lists (centers / teams / owners) ----
    $isGlobal = false;
    $scopeTeamIds = [];
    $scopeCenterIds = [];
    foreach (rbac_unified_load_user_scopes($uid) as $s) {
        if (($s['scope_type'] ?? '') === 'GLOBAL') {
            $isGlobal = true;
        } elseif (($s['scope_type'] ?? '') === 'TEAM') {
            $scopeTeamIds[] = (int) ($s['team_id'] ?? 0);
        } elseif (($s['scope_type'] ?? '') === 'CENTER') {
            $scopeCenterIds[] = (int) ($s['center_id'] ?? 0);
        }
    }

    $centerOptions = get_centers_for_dropdown();
    if (!$isGlobal) {
        $centerOptions = array_values(array_filter($centerOptions, function ($c) {
            global $scopeCenterIds;
            return in_array((int) $c['id'], $scopeCenterIds, true);
        }));
    }
    $teamOptions = [];
    if ($isGlobal) {
        $db = db_open();
        $stmt = $db->query("
            SELECT t.value AS id, t.name, t.center_id, c.name AS center_name, c.prefix AS center_prefix
            FROM team t
            LEFT JOIN centers c ON t.center_id = c.id
            ORDER BY c.name, t.name
        ");
        $teamOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);
    } else {
        $db = db_open();
        $clauses = [];
        if ($scopeTeamIds) {
            $clauses[] = "t.value IN (" . implode(',', array_map('intval', array_unique($scopeTeamIds))) . ")";
        }
        if ($scopeCenterIds) {
            $clauses[] = "t.center_id IN (" . implode(',', array_map('intval', array_unique($scopeCenterIds))) . ")";
        }
        if ($clauses) {
            $stmt = $db->prepare("
                SELECT t.value AS id, t.name, t.center_id, c.name AS center_name, c.prefix AS center_prefix
                FROM team t
                LEFT JOIN centers c ON t.center_id = c.id
                WHERE " . implode(' OR ', $clauses) . "
                ORDER BY c.name, t.name
            ");
            $stmt->execute();
            $teamOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        db_close($db);
    }

    // Group teams by center for optgroup rendering (matches the Team field on the risk form).
    $teamOptionsGrouped = [];
    foreach ($teamOptions as $teamRow) {
        $cid = (int)($teamRow['center_id'] ?? 0);
        if (!isset($teamOptionsGrouped[$cid])) {
            $teamOptionsGrouped[$cid] = [
                'name' => $cid === 0 ? 'No Center' : (string)($teamRow['center_name'] ?? ''),
                'prefix' => $cid === 0 ? '' : (string)($teamRow['center_prefix'] ?? ''),
                'teams' => [],
            ];
        }
        $teamOptionsGrouped[$cid]['teams'][] = $teamRow;
    }

    // Team -> center map (used to derive Center when a Team is selected).
    $teamCenterMap = [];
    $db = db_open();
    if ($isGlobal) {
        $stmt = $db->query("SELECT value, center_id FROM team");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $teamRow) {
            $teamCenterMap[(int) $teamRow['value']] = (int) $teamRow['center_id'];
        }
    } else {
        $clauses = [];
        if ($scopeTeamIds) {
            $clauses[] = "value IN (" . implode(',', array_map('intval', array_unique($scopeTeamIds))) . ")";
        }
        if ($scopeCenterIds) {
            $clauses[] = "center_id IN (" . implode(',', array_map('intval', array_unique($scopeCenterIds))) . ")";
        }
        if ($clauses) {
            $stmt = $db->prepare("SELECT value, center_id FROM team WHERE " . implode(' OR ', $clauses));
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $teamRow) {
                $teamCenterMap[(int) $teamRow['value']] = (int) $teamRow['center_id'];
            }
        }
    }
    db_close($db);

    // Scope-aware owner candidates: users with a role_scope inside the actor's scope.
    $ownerOptions = [];
    $db = db_open();
    if ($isGlobal) {
        $sql = "SELECT DISTINCT u.value AS id, u.name FROM `user` u JOIN role_scopes rs ON rs.user_id = u.value ORDER BY u.name ASC";
        $stmt = $db->query($sql);
        $ownerOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $clauses = [];
        if ($scopeTeamIds) {
            $clauses[] = "(rs.scope_type = 'TEAM' AND rs.team_id IN (" . implode(',', array_map('intval', array_unique($scopeTeamIds))) . "))";
        }
        if ($scopeCenterIds) {
            $clauses[] = "(rs.scope_type = 'CENTER' AND rs.center_id IN (" . implode(',', array_map('intval', array_unique($scopeCenterIds))) . "))";
        }
        if ($clauses) {
            $stmt = $db->prepare(
                "SELECT DISTINCT u.value AS id, u.name FROM `user` u JOIN role_scopes rs ON rs.user_id = u.value
                 WHERE " . implode(' OR ', $clauses) . " ORDER BY u.name ASC"
            );
            $stmt->execute();
            $ownerOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    db_close($db);

    // ---- Actions (server-side forms calling the canonical service layer) ----
    if (isset($_POST['pm_create']) && $canCreate) {
        $data = $_POST;
        unset($data['pm_create']);
        // Center is DERIVED from team by the canonical scope resolver
        // (project_resolve_scope). Never submit a conflicting center alongside a team.
        if (!empty($data['team_id'])) {
            unset($data['center_id']);
        }
        $result = project_create($uid, $data);
        set_alert(true, (($result['error'] ?? null) !== null || ($result['id'] ?? 0) <= 0) ? "bad" : "good",
            ($result['error'] ?? null) ? $result['error'] : $t('ProjectUICreated', 'Project created.'));
        refresh();
    }
    if (isset($_POST['pm_update']) && $canUpdate) {
        $pid = (int) ($_POST['project_id'] ?? 0);
        $project = project_get($pid);
        if ($project !== null && project_in_user_scope($uid, $project)) {
            $data = $_POST;
            unset($data['pm_update'], $data['project_id']);
            // Lifecycle is the Security Gate's authority; never edited from this page.
            unset($data['lifecycle_stage']);
            // project_update() falls back to the stored center_id when center is
            // absent, so when the team changes we must force center = team's center
            // (the canonical resolver rejects a stale center for the new team).
            if (!empty($data['team_id'])) {
                $teamCenter = (int) get_center_id_for_team((int) $data['team_id']);
                $data['center_id'] = $teamCenter > 0 ? $teamCenter : ($project['center_id'] ?? null);
            }
            $result = project_update($uid, $pid, $data);
            set_alert(true, ($result['success'] ?? false) ? "good" : "bad", ($result['error'] ?? $t('ProjectUIUpdated', 'Project updated.')));
        } else {
            set_alert(true, "bad", $t('ProjectUINotFoundOrOutOfScope', 'Project not found or out of scope.'));
        }
        refresh();
    }
    if (isset($_POST['pm_delete']) && $canDelete) {
        $pid = (int) ($_POST['project_id'] ?? 0);
        $project = project_get($pid);
        // Destructive delete is limited to draft projects (evidence of later
        // lifecycle stages is preserved); the canonical service audits the delete.
        if ($project !== null && project_in_user_scope($uid, $project) && ($project['lifecycle_stage'] ?? '') === 'draft') {
            $result = project_delete($uid, $pid);
            set_alert(true, ($result['success'] ?? false) ? "good" : "bad", ($result['error'] ?? $t('ProjectUIDeleted', 'Project deleted.')));
        } else {
            set_alert(true, "bad", $t('ProjectUIDeleteDraftOnly', 'Only draft projects can be deleted from the management page.'));
        }
        refresh();
    }

    // ---- Filters (server-side) ----
    $filters = [
        'lifecycle_stage' => isset($_GET['lifecycle_stage']) ? (string) $_GET['lifecycle_stage'] : '',
        'classification'  => isset($_GET['classification']) ? (string) $_GET['classification'] : '',
        'project_type'    => isset($_GET['project_type']) ? (string) $_GET['project_type'] : '',
        'center_id'       => isset($_GET['center_id']) ? (int) $_GET['center_id'] : '',
        'team_id'         => isset($_GET['team_id']) ? (int) $_GET['team_id'] : '',
        'project_owner'   => isset($_GET['project_owner']) ? (int) $_GET['project_owner'] : '',
        'search'          => isset($_GET['search']) ? (string) $_GET['search'] : '',
    ];
    $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
    $sort = isset($_GET['sort']) ? (string) $_GET['sort'] : 'value';
    $direction = isset($_GET['direction']) && strtolower((string) $_GET['direction']) === 'desc' ? 'desc' : 'asc';

    $listing = project_list_management($uid, $filters, $page, 20, $sort, $direction);

    $classificationLabels = [
        'low' => $t('ProjectClassLow', 'LOW'),
        'medium' => $t('ProjectClassMedium', 'MEDIUM'),
        'high' => $t('ProjectClassHigh', 'HIGH'),
        'critical' => $t('ProjectClassCritical', 'CRITICAL'),
    ];
    $lifecycleLabels = [
        'draft' => $t('ProjectLifecycleDraft', 'Draft'),
        'active' => $t('ProjectLifecycleActive', 'Active'),
        'completed' => $t('ProjectLifecycleCompleted', 'Completed'),
        'closed' => $t('ProjectLifecycleClosed', 'Closed'),
    ];
    $projectTypes = [
        'new_development' => $t('ProjectTypeNewDevelopment', 'New Development'),
        'enhancement' => $t('ProjectTypeEnhancement', 'Enhancement'),
        'integration' => $t('ProjectTypeIntegration', 'Integration'),
        'infrastructure' => $t('ProjectTypeInfrastructure', 'Infrastructure'),
        'other' => $t('ProjectTypeOther', 'Other'),
    ];
    $intakeOptions = [
        'internet_exposure' => [
            'none' => $t('ProjectIntakeNone', 'None'),
            'internal' => $t('ProjectIntakeInternal', 'Internal'),
            'public' => $t('ProjectIntakePublic', 'Public'),
        ],
        'criticality' => [
            'low' => $t('ProjectIntakeLow', 'Low'),
            'medium' => $t('ProjectIntakeMedium', 'Medium'),
            'high' => $t('ProjectIntakeHigh', 'High'),
            'critical' => $t('ProjectIntakeCritical', 'Critical'),
        ],
        'third_party' => [
            'none' => $t('ProjectIntakeNone', 'None'),
            'involved' => $t('ProjectIntakeInvolved', 'Involved'),
            'outsourced' => $t('ProjectIntakeOutsourced', 'Outsourced'),
        ],
        'cloud' => ['none' => $t('ProjectIntakeNone', 'None'), 'saas' => 'SaaS', 'paas' => 'PaaS', 'iaas' => 'IaaS'],
        'ai_used' => [
            'none' => $t('ProjectIntakeNone', 'None'),
            'assisted' => $t('ProjectIntakeAssisted', 'Assisted'),
            'core' => $t('ProjectIntakeCore', 'Core'),
        ],
        'privileged_access' => [
            'none' => $t('ProjectIntakeNone', 'None'),
            'limited' => $t('ProjectIntakeLimited', 'Limited'),
            'broad' => $t('ProjectIntakeBroad', 'Broad'),
        ],
    ];

    $sortUrl = function ($field) use ($sort, $direction, $filters, $page) {
        $dir = ($sort === $field && $direction === 'asc') ? 'desc' : 'asc';
        $q = http_build_query(array_filter(array_merge($filters, ['sort' => $field, 'direction' => $dir, 'page' => $page])));
        return 'management.php?' . $q;
    };
    $pageUrl = function ($p) use ($sort, $direction, $filters) {
        $q = http_build_query(array_filter(array_merge($filters, ['sort' => $sort, 'direction' => $direction, 'page' => $p])));
        return 'management.php?' . $q;
    };
?>

<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header">
                <div class="d-flex justify-content-between align-items-center">
                    <h4 class="card-title m-b-0"><?= $t('ProjectUIManagement', 'Project Management'); ?></h4>
                    <?php if ($canCreate): ?>
                        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createProjectModal">
                            <i class="fas fa-plus"></i> <?= $t('ProjectUINewProject', 'New Project'); ?>
                        </button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <form method="get" class="mb-3">
                    <div class="row">
                        <div class="col-md-2 mb-2"><input type="text" name="search" class="form-control" placeholder="<?= $t('ProjectUISearchById', 'Search (project id)'); ?>" value="<?= $escaper->escapeHtml($filters['search']); ?>"></div>
                        <div class="col-md-2 mb-2">
                            <select name="lifecycle_stage" class="form-control">
                                <option value=""><?= $t('ProjectUIStatusAll', 'Status (All)'); ?></option>
                                <?php foreach ($lifecycleLabels as $k => $v): ?>
                                    <option value="<?= $k; ?>" <?= $filters['lifecycle_stage'] === $k ? 'selected' : ''; ?>><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 mb-2">
                            <select name="classification" class="form-control">
                                <option value=""><?= $t('ProjectUIClassificationAll', 'Classification (All)'); ?></option>
                                <?php foreach ($classificationLabels as $k => $v): ?>
                                    <option value="<?= $k; ?>" <?= $filters['classification'] === $k ? 'selected' : ''; ?>><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 mb-2">
                            <select name="center_id" class="form-control">
                                <option value=""><?= $t('ProjectUICenterAll', 'Center (All)'); ?></option>
                                <?php foreach ($centerOptions as $c): ?>
                                    <option value="<?= (int) $c['id']; ?>" <?= (int) $filters['center_id'] === (int) $c['id'] ? 'selected' : ''; ?>><?= $escaper->escapeHtml($c['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 mb-2">
                            <select name="team_id" class="form-control">
                                <option value=""><?= $t('ProjectUITeamAll', 'Team (All)'); ?></option>
                                <?php foreach ($teamOptions as $t2): ?>
                                    <option value="<?= (int) $t2['id']; ?>" <?= (int) $filters['team_id'] === (int) $t2['id'] ? 'selected' : ''; ?>><?= $escaper->escapeHtml($t2['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 mb-2">
                            <select name="project_owner" class="form-control">
                                <option value=""><?= $t('ProjectUIOwnerAll', 'Owner (All)'); ?></option>
                                <?php foreach ($ownerOptions as $o): ?>
                                    <option value="<?= (int) $o['id']; ?>" <?= (int) $filters['project_owner'] === (int) $o['id'] ? 'selected' : ''; ?>><?= $escaper->escapeHtml($o['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-2 mb-2">
                            <select name="project_type" class="form-control">
                                <option value=""><?= $t('ProjectUITypeAll', 'Type (All)'); ?></option>
                                <?php foreach ($projectTypes as $k => $v): ?>
                                    <option value="<?= $k; ?>" <?= $filters['project_type'] === $k ? 'selected' : ''; ?>><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-10 mb-2">
                            <button type="submit" class="btn btn-info"><i class="fas fa-filter"></i> <?= $t('ProjectUIApplyFilters', 'Apply Filters'); ?></button>
                            <a href="management.php" class="btn btn-secondary"><i class="fas fa-times"></i> <?= $t('ProjectUIClear', 'Clear'); ?></a>
                        </div>
                    </div>
                </form>

                <table class="table table-bordered table-striped">
                    <thead>
                    <tr>
                        <th><a href="<?= $sortUrl('value'); ?>"><?= $t('ProjectUIId', 'ID'); ?></a></th>
                        <th><a href="<?= $sortUrl('name'); ?>"><?= $t('ProjectUIName', 'Name'); ?></a></th>
                        <th><?= $t('ProjectUIOwner', 'Owner'); ?></th>
                        <th><?= $t('ProjectUITechnicalOwner', 'Technical Owner'); ?></th>
                        <th><?= $t('ProjectUICenter', 'Center'); ?></th>
                        <th><?= $t('ProjectUITeam', 'Team'); ?></th>
                        <th><a href="<?= $sortUrl('project_type'); ?>"><?= $t('ProjectUIType', 'Type'); ?></a></th>
                        <th><a href="<?= $sortUrl('classification'); ?>"><?= $t('ProjectUIClass', 'Class'); ?></a></th>
                        <th><a href="<?= $sortUrl('planned_go_live'); ?>"><?= $t('ProjectUIGoLive', 'Go-Live'); ?></a></th>
                        <th><a href="<?= $sortUrl('lifecycle_stage'); ?>"><?= $t('ProjectUIStatus', 'Status'); ?></a></th>
                        <th><?= $t('ProjectUIActions', 'Actions'); ?></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($listing['projects'])): ?>
                        <tr><td colspan="11" class="text-center"><?= $t('ProjectUINoProjects', 'No projects found.'); ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($listing['projects'] as $p): ?>
                        <tr>
                            <td><?= (int) $p['id']; ?></td>
                            <td><?= $escaper->escapeHtml((string) ($p['name'] ?? '')); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($p['project_owner_name'] ?? '')); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($p['technical_owner_name'] ?? '')); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($p['center_name'] ?? '')); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($p['team_name'] ?? '')); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($projectTypes[$p['project_type'] ?? ''] ?? ($p['project_type'] ?? ''))); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($classificationLabels[$p['classification'] ?? ''] ?? ($p['classification'] ?? ''))); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($p['planned_go_live'] ?? '')); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($lifecycleLabels[$p['lifecycle_stage'] ?? ''] ?? ($p['lifecycle_stage'] ?? ''))); ?></td>
                            <td>
                                <a href="../projects/detail.php?id=<?= (int) $p['id']; ?>" class="btn btn-sm btn-outline-secondary" title="<?= $t('ProjectUIDetail', 'Project Detail'); ?>"><i class="fas fa-eye"></i></a>
                                <?php if ($canUpdate): ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editProjectModal"
                                            data-json="<?= $escaper->escapeHtml(json_encode($p)); ?>"><i class="fas fa-edit"></i></button>
                                <?php endif; ?>
                                <?php if ($canDelete && ($p['lifecycle_stage'] ?? '') === 'draft'): ?>
                                    <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#deleteProjectModal"
                                            data-json="<?= $escaper->escapeHtml(json_encode($p)); ?>"><i class="fas fa-trash"></i></button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <nav>
                    <ul class="pagination justify-content-end">
                        <li class="page-item <?= $page <= 1 ? 'disabled' : ''; ?>">
                            <a class="page-link" href="<?= $pageUrl(max(1, $page - 1)); ?>"><?= $t('ProjectUIPrev', 'Prev'); ?></a>
                        </li>
                        <?php for ($i = 1; $i <= $listing['pages']; $i++): ?>
                            <li class="page-item <?= $i === $page ? 'active' : ''; ?>">
                                <a class="page-link" href="<?= $pageUrl($i); ?>"><?= $i; ?></a>
                            </li>
                        <?php endfor; ?>
                        <li class="page-item <?= $page >= $listing['pages'] ? 'disabled' : ''; ?>">
                            <a class="page-link" href="<?= $pageUrl($page + 1); ?>"><?= $t('ProjectUINext', 'Next'); ?></a>
                        </li>
                    </ul>
                </nav>
                <div class="text-muted"><?= str_replace(['%1', '%2'], [count($listing['projects']), (int) $listing['total']], $t('ProjectUIShowingCount', 'Showing %1 of %2 projects.')); ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Create Project Modal -->
<?php if ($canCreate): ?>
<div class="modal fade" id="createProjectModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <form method="post" action="">
                <input type="hidden" name="pm_create" value="1">
                <div class="modal-header">
                    <h5 class="modal-title"><?= $t('ProjectUINewProject', 'New Project'); ?></h5>
                    <button type="button" class="close" data-bs-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIProjectName', 'Project Name'); ?> <span class="text-danger">*</span></label>
                            <input type="text" name="name" class="form-control" required>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUITeam', 'Team'); ?></label>
                            <select name="team_id" id="create_team_id" class="form-control">
                                <option value=""><?= $t('ProjectUISelect', '-- Select --'); ?></option>
                                <?php foreach ($teamOptions as $t2): ?>
                                    <option value="<?= (int) $t2['id']; ?>"><?= $escaper->escapeHtml($t2['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUICenter', 'Center'); ?></label>
                            <select name="center_id" id="create_center_id" class="form-control">
                                <option value=""><?= $t('ProjectUISelect', '-- Select --'); ?></option>
                                <?php foreach ($centerOptions as $c): ?>
                                    <option value="<?= (int) $c['id']; ?>"><?= $escaper->escapeHtml($c['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIProjectOwner', 'Project Owner'); ?></label>
                            <select name="project_owner" class="form-control">
                                <option value=""><?= $t('ProjectUISelect', '-- Select --'); ?></option>
                                <?php foreach ($ownerOptions as $o): ?>
                                    <option value="<?= (int) $o['id']; ?>"><?= $escaper->escapeHtml($o['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUITechnicalOwner', 'Technical Owner'); ?></label>
                            <select name="technical_owner" class="form-control">
                                <option value=""><?= $t('ProjectUISelect', '-- Select --'); ?></option>
                                <?php foreach ($ownerOptions as $o): ?>
                                    <option value="<?= (int) $o['id']; ?>"><?= $escaper->escapeHtml($o['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIProjectType', 'Project Type'); ?></label>
                            <select name="project_type" class="form-control">
                                <option value=""><?= $t('ProjectUISelect', '-- Select --'); ?></option>
                                <?php foreach ($projectTypes as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIPlannedGoLive', 'Planned Go-Live'); ?></label>
                            <input type="date" name="planned_go_live" class="form-control">
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIInternetExposure', 'Internet Exposure'); ?></label>
                            <select name="internet_exposure" class="form-control">
                                <?php foreach ($intakeOptions['internet_exposure'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUICriticality', 'Criticality'); ?></label>
                            <select name="criticality" class="form-control">
                                <?php foreach ($intakeOptions['criticality'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIThirdParty', 'Third Party'); ?></label>
                            <select name="third_party" class="form-control">
                                <?php foreach ($intakeOptions['third_party'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUICloud', 'Cloud'); ?></label>
                            <select name="cloud" class="form-control">
                                <?php foreach ($intakeOptions['cloud'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIAiUsed', 'AI Used'); ?></label>
                            <select name="ai_used" class="form-control">
                                <?php foreach ($intakeOptions['ai_used'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIPrivilegedAccess', 'Privileged Access'); ?></label>
                            <select name="privileged_access" class="form-control">
                                <?php foreach ($intakeOptions['privileged_access'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $t('ProjectUICancel', 'Cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?= $t('ProjectUICreateProject', 'Create Project'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Edit Project Modal -->
<?php if ($canUpdate): ?>
<div class="modal fade" id="editProjectModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <form method="post" action="">
                <input type="hidden" name="pm_update" value="1">
                <input type="hidden" name="project_id" id="edit_project_id">
                <div class="modal-header">
                    <h5 class="modal-title"><?= $t('ProjectUIEditProject', 'Edit Project'); ?></h5>
                    <button type="button" class="close" data-bs-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIProjectName', 'Project Name'); ?> <span class="text-danger">*</span></label>
                            <input type="text" name="name" id="edit_name" class="form-control" required>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUITeam', 'Team'); ?></label>
                            <select name="team_id" id="edit_team_id" class="form-control">
                                <option value=""><?= $t('ProjectUISelect', '-- Select --'); ?></option>
                                <?php foreach ($teamOptionsGrouped as $center): ?>
                                    <optgroup label="<?= $escaper->escapeHtml($center['prefix'] ? '[' . $center['prefix'] . '] ' . $center['name'] : $center['name']); ?>">
                                        <?php foreach ($center['teams'] as $t2): ?>
                                            <option value="<?= (int) $t2['id']; ?>"><?= $escaper->escapeHtml($t2['name']); ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUICenter', 'Center'); ?></label>
                            <select name="center_id" id="edit_center_id" class="form-control">
                                <option value=""><?= $t('ProjectUISelect', '-- Select --'); ?></option>
                                <?php foreach ($centerOptions as $c): ?>
                                    <option value="<?= (int) $c['id']; ?>"><?= $escaper->escapeHtml($c['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIProjectOwner', 'Project Owner'); ?></label>
                            <select name="project_owner" id="edit_project_owner" class="form-control">
                                <option value=""><?= $t('ProjectUISelect', '-- Select --'); ?></option>
                                <?php foreach ($ownerOptions as $o): ?>
                                    <option value="<?= (int) $o['id']; ?>"><?= $escaper->escapeHtml($o['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUITechnicalOwner', 'Technical Owner'); ?></label>
                            <select name="technical_owner" id="edit_technical_owner" class="form-control">
                                <option value=""><?= $t('ProjectUISelect', '-- Select --'); ?></option>
                                <?php foreach ($ownerOptions as $o): ?>
                                    <option value="<?= (int) $o['id']; ?>"><?= $escaper->escapeHtml($o['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIProjectType', 'Project Type'); ?></label>
                            <select name="project_type" id="edit_project_type" class="form-control">
                                <option value=""><?= $t('ProjectUISelect', '-- Select --'); ?></option>
                                <?php foreach ($projectTypes as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIPlannedGoLive', 'Planned Go-Live'); ?></label>
                            <input type="date" name="planned_go_live" id="edit_planned_go_live" class="form-control">
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUICriticality', 'Criticality'); ?></label>
                            <select name="criticality" id="edit_criticality" class="form-control">
                                <?php foreach ($intakeOptions['criticality'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIInternetExposure', 'Internet Exposure'); ?></label>
                            <select name="internet_exposure" id="edit_internet_exposure" class="form-control">
                                <?php foreach ($intakeOptions['internet_exposure'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIThirdParty', 'Third Party'); ?></label>
                            <select name="third_party" id="edit_third_party" class="form-control">
                                <?php foreach ($intakeOptions['third_party'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUICloud', 'Cloud'); ?></label>
                            <select name="cloud" id="edit_cloud" class="form-control">
                                <?php foreach ($intakeOptions['cloud'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIAiUsed', 'AI Used'); ?></label>
                            <select name="ai_used" id="edit_ai_used" class="form-control">
                                <?php foreach ($intakeOptions['ai_used'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-2">
                            <label><?= $t('ProjectUIPrivilegedAccess', 'Privileged Access'); ?></label>
                            <select name="privileged_access" id="edit_privileged_access" class="form-control">
                                <?php foreach ($intakeOptions['privileged_access'] as $k => $v): ?>
                                    <option value="<?= $k; ?>"><?= $v; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $t('ProjectUICancel', 'Cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?= $t('ProjectUISaveChanges', 'Save Changes'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Delete Project Modal -->
<?php if ($canDelete): ?>
<div class="modal fade" id="deleteProjectModal" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <form method="post" action="">
                <input type="hidden" name="pm_delete" value="1">
                <input type="hidden" name="project_id" id="delete_project_id">
                <div class="modal-header">
                    <h5 class="modal-title text-danger"><?= $t('ProjectUIDeleteProject', 'Delete Project'); ?></h5>
                    <button type="button" class="close" data-bs-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body" id="deleteProjectBody"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $t('ProjectUICancel', 'Cancel'); ?></button>
                    <button type="submit" class="btn btn-danger"><?= $t('ProjectUIDelete', 'Delete'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
$(function () {
    var teamCenterMap = <?= json_encode($teamCenterMap); ?>;

    // Center is derived from Team by the canonical scope resolver; sync the UI.
    $('#create_team_id').on('change', function () {
        var cid = teamCenterMap[$(this).val()] || '';
        $('#create_center_id').val(cid);
    });
    $('#edit_team_id').on('change', function () {
        var cid = teamCenterMap[$(this).val()] || '';
        $('#edit_center_id').val(cid);
    });

    function rowOf(btn) {
        // .attr() returns the raw attribute string (HTML-unescaped); jQuery .data()
        // would auto-parse the object-ish value, so JSON.parse would throw.
        return JSON.parse($(btn).attr('data-json'));
    }
    var labels = <?= json_encode(['classificationLabels' => $classificationLabels, 'lifecycleLabels' => $lifecycleLabels]); ?>;

    $(document).on('click', '[data-bs-target="#editProjectModal"]', function () {
        var p = rowOf(this);
        $('#edit_project_id').val(p.id);
        $('#edit_name').val(p.name || '');
        $('#edit_team_id').val(p.team_id || '');
        $('#edit_center_id').val(p.center_id || '');
        $('#edit_project_owner').val(p.project_owner || '');
        $('#edit_technical_owner').val(p.technical_owner || '');
        $('#edit_project_type').val(p.project_type || '');
        $('#edit_planned_go_live').val(p.planned_go_live || '');
        $('#edit_criticality').val(p.criticality || '');
        $('#edit_internet_exposure').val(p.internet_exposure || '');
        $('#edit_third_party').val(p.third_party || '');
        $('#edit_cloud').val(p.cloud || '');
        $('#edit_ai_used').val(p.ai_used || '');
        $('#edit_privileged_access').val(p.privileged_access || '');
    });

    $(document).on('click', '[data-bs-target="#deleteProjectModal"]', function () {
        var p = rowOf(this);
        var confirmText = <?= json_encode($t('ProjectUIDeleteConfirm', 'Delete draft project %1 (id %2)? This cannot be undone.')); ?>;
        $('#delete_project_id').val(p.id);
        var msg = confirmText
            .replace('%1', '<strong>' + $('<div>').text(p.name || '').html() + '</strong>')
            .replace('%2', p.id);
        $('#deleteProjectBody').html(msg);
    });
});
</script>

<?php render_footer(); ?>