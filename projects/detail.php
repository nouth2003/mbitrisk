<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    /**
     * Project Detail — the central navigation hub for one Project.
     *
     * Read-only UI over the canonical Project domain + the Phase 9 reporting
     * projection (security_report_project_posture). It never mutates Risk/CE/
     * Compliance/Finding/Reconciliation/Gate/Monitoring data and never calls
     * compute_ce_pipeline()/get_risk_scores().
     */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    render_header_and_sidebar([], []);

    require_once(realpath(__DIR__ . '/../includes/functions.php'));
    require_once(realpath(__DIR__ . '/../includes/rbac_unified.php'));
    require_once(realpath(__DIR__ . '/../includes/project_security.php'));
    require_once(realpath(__DIR__ . '/../includes/security_reporting.php'));
    require_once(realpath(__DIR__ . '/../includes/project_risk.php'));

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

    // Local translation helper — falls back to the English text when a key is
    // not yet present in the active language file.
    $lang = (isset($lang) && is_array($lang)) ? $lang : [];
    $t = static function (string $key, string $fallback = '') use ($lang): string {
        return isset($lang[$key]) && $lang[$key] !== '' ? (string) $lang[$key] : $fallback;
    };

    if ($uid <= 0 || !rbac_can($uid, 'project.view')) {
        set_alert(true, "bad", $t('ProjectUINoPermissionView', 'You do not have permission to view projects.'));
        refresh('../projects/management.php');
    }

    $project = project_get($id);
    if ($project === null) {
        set_alert(true, "bad", str_replace('%1', (string) $id, $t('ProjectUIProjectNotFoundId', 'Project not found (id %1).')));
        refresh('../projects/management.php');
    }
    if (!project_in_user_scope($uid, $project)) {
        set_alert(true, "bad", $t('ProjectUIOutsideScope', 'Project is outside your scope.'));
        refresh('../projects/management.php');
    }

    $canUpdateProject = rbac_can($uid, 'project.update');

    // ---- Security Risk actions (canonical Project↔Risk relationship; no Risk mutation) ----
    if (isset($_POST['pr_create']) && $canUpdateProject) {
        $result = project_risk_create($uid, $id, $_POST);
        set_alert(true, ($result['error'] ?? null) !== null ? "bad" : "good",
            ($result['error'] ?? null) ? $result['error'] : $t('ProjectUISecurityRiskCreated', 'Security risk created and linked.'));
        refresh();
    }
    if (isset($_POST['pr_link']) && $canUpdateProject) {
        $result = project_risk_link($uid, $id, (int) ($_POST['risk_id'] ?? 0), (string) ($_POST['relationship_type'] ?? 'linked'));
        set_alert(true, ($result['error'] ?? null) !== null ? "bad" : "good",
            ($result['error'] ?? null) ? $result['error'] : $t('ProjectUIRiskLinked', 'Risk linked to project.'));
        refresh();
    }
    if (isset($_POST['pr_unlink']) && $canUpdateProject) {
        $result = project_risk_unlink($uid, $id, (int) ($_POST['risk_id'] ?? 0));
        set_alert(true, ($result['success'] ?? false) ? "good" : "bad",
            ($result['error'] ?? $t('ProjectUIRiskUnlinked', 'Risk unlinked from project.')));
        refresh();
    }

    // Canonical reporting projection (read-only security summary).
    $posture = security_report_project_posture($uid, $id);
    if (isset($posture['error'])) {
        set_alert(true, "bad", $posture['error']);
        refresh('../projects/management.php');
    }

    // Canonical Project↔Risk relationship (reads stored Risk/CE/control/treatment data).
    $riskFilters = [
        'risk_level'        => isset($_GET['risk_level']) ? (string) $_GET['risk_level'] : '',
        'status'            => isset($_GET['risk_status']) ? (string) $_GET['risk_status'] : '',
        'treatment_status'  => isset($_GET['treatment_status']) ? (string) $_GET['treatment_status'] : '',
    ];
    $projectRiskData = project_risk_list($uid, $id, array_filter($riskFilters));
    $projectRisks = $projectRiskData['risks'];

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
    $intakeLabels = [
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
    $projectTypes = [
        'new_development' => $t('ProjectTypeNewDevelopment', 'New Development'),
        'enhancement' => $t('ProjectTypeEnhancement', 'Enhancement'),
        'integration' => $t('ProjectTypeIntegration', 'Integration'),
        'infrastructure' => $t('ProjectTypeInfrastructure', 'Infrastructure'),
        'other' => $t('ProjectTypeOther', 'Other'),
    ];
    $riskLevelLabels = [
        'low' => $t('ProjectUIRiskLevelLow', 'Low'),
        'medium' => $t('ProjectUIRiskLevelMedium', 'Medium'),
        'high' => $t('ProjectUIRiskLevelHigh', 'High'),
        'very high' => $t('ProjectUIRiskLevelVeryHigh', 'Very High'),
        'critical' => $t('ProjectUIRiskLevelCritical', 'Critical'),
    ];
    $treatmentLabels = [
        'draft' => $t('ProjectUITreatmentDraft', 'Draft'),
        'planned' => $t('ProjectUITreatmentPlanned', 'Planned'),
        'in_progress' => $t('ProjectUITreatmentInProgress', 'In Progress'),
        'completed' => $t('ProjectUITreatmentCompleted', 'Completed'),
        'cancelled' => $t('ProjectUITreatmentCancelled', 'Cancelled'),
    ];

    $ownerName = fn ($oid) => $oid > 0 ? (string) get_name_by_value('user', (int) $oid) : '';
    $teamName = fn ($tid) => $tid > 0 ? (string) get_name_by_value('team', (int) $tid) : '';
    $centerName = fn ($cid) => $cid > 0 ? (string) get_name_by_value('centers', (int) $cid, '', true) : '';

    $classificationSource = $t('ProjectUICalculated', 'Calculated');
    if (!empty($project['classification_override'])) {
        $classificationSource = str_replace(
            '%1',
            ($classificationLabels[$project['classification_override']] ?? strtoupper((string) $project['classification_override'])),
            $t('ProjectUIOverridePrefix', 'Override: %1')
        );
    }

    // ---------------------------------------------------------------------
    // Dashboard presentation helpers. View-only: these only format values that
    // are already provided by the canonical project/posture services above and
    // never recompute Risk/CE or mutate data.
    // ---------------------------------------------------------------------
    $dashValue = static function ($value) use ($escaper) {
        $value = trim((string) $value);
        return $value === '' ? '<span class="pd-muted">&mdash;</span>' : $escaper->escapeHtml($value);
    };
    $dashBadge = static function ($raw, array $labels, array $classes) use ($escaper) {
        $raw = (string) $raw;
        if ($raw === '') {
            return '<span class="pd-muted">&mdash;</span>';
        }
        $class = $classes[$raw] ?? 'pd-badge-neutral';
        $label = $labels[$raw] ?? $raw;
        return '<span class="pd-badge ' . $class . '">' . $escaper->escapeHtml((string) $label) . '</span>';
    };

    $lifecycleBadges = ['draft' => 'pd-badge-warning', 'active' => 'pd-badge-success', 'completed' => 'pd-badge-info', 'closed' => 'pd-badge-neutral'];
    $classificationBadges = ['low' => 'pd-badge-success', 'medium' => 'pd-badge-info', 'high' => 'pd-badge-warning', 'critical' => 'pd-badge-danger'];
    $intakeBadges = [
        'internet_exposure'  => ['none' => 'pd-badge-neutral', 'internal' => 'pd-badge-info', 'public' => 'pd-badge-danger'],
        'criticality'        => ['low' => 'pd-badge-success', 'medium' => 'pd-badge-info', 'high' => 'pd-badge-warning', 'critical' => 'pd-badge-danger'],
        'third_party'        => ['none' => 'pd-badge-neutral', 'involved' => 'pd-badge-warning', 'outsourced' => 'pd-badge-warning'],
        'cloud'              => ['none' => 'pd-badge-neutral', 'saas' => 'pd-badge-info', 'paas' => 'pd-badge-info', 'iaas' => 'pd-badge-info'],
        'ai_used'            => ['none' => 'pd-badge-neutral', 'assisted' => 'pd-badge-info', 'core' => 'pd-badge-warning'],
        'privileged_access'  => ['none' => 'pd-badge-neutral', 'limited' => 'pd-badge-info', 'broad' => 'pd-badge-warning'],
    ];
    $riskLevelOrder = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3, 'very high' => 4, 'critical' => 5];
    $riskLevelMetric = ['low' => 'pd-metric-success', 'medium' => 'pd-metric-info', 'high' => 'pd-metric-warning', 'very high' => 'pd-metric-danger', 'critical' => 'pd-metric-danger'];
    $statusBadge = static function ($status) {
        $s = strtolower(trim((string) $status));
        if ($s === '') {
            return 'pd-badge-neutral';
        }
        if (preg_match('/fail|reject|block|deny|denied|overdue|error|critical|suspend/', $s)) {
            return 'pd-badge-danger';
        }
        if (preg_match('/condition|pending|warn|stale|review|draft|not_ready|planned|progress|await|reassess|partial|due/', $s)) {
            return 'pd-badge-warning';
        }
        if (preg_match('/pass|approv|green|clear|active|current|complete|monitor|valid|final/', $s)) {
            return 'pd-badge-success';
        }
        return 'pd-badge-info';
    };

    $riskLevels = (array) ($posture['risk']['by_level'] ?? []);
    uksort($riskLevels, static function ($a, $b) use ($riskLevelOrder) {
        return ($riskLevelOrder[strtolower((string) $a)] ?? 99) <=> ($riskLevelOrder[strtolower((string) $b)] ?? 99);
    });
    $highestRiskLevel = $riskLevels !== [] ? (string) array_key_last($riskLevels) : '';
?>

<style>
/* ---------------------------------------------------------------------------
   Compact Project Security Dashboard (scoped to .project-security-dashboard).
   Every rule is scoped under the dashboard root, so it cannot affect the
   Security Risks section that renders below (outside this root).
   --------------------------------------------------------------------------- */
.project-security-dashboard {
    --pd-border: #e6e9ef;
    --pd-muted: #8a94a6;
    --pd-info: #27a9e3;
    --pd-success: #51a351;
    --pd-warning: #ffb848;
    --pd-danger: #ed3139;
    color: #1f2733;
    font-size: .8rem;
    line-height: 1.35;
}
.project-security-dashboard > .row + .row { margin-top: .5rem; }
.project-security-dashboard .pd-card {
    background: #fff;
    border: 1px solid var(--pd-border);
    border-radius: 10px;
    box-shadow: 0 1px 2px rgba(16, 24, 40, .04);
    height: 100%;
    margin: 0;
}
.project-security-dashboard .pd-card-head {
    display: flex;
    align-items: center;
    gap: .4rem;
    padding: .38rem .65rem;
    border-bottom: 1px solid var(--pd-border);
}
.project-security-dashboard .pd-card-head h6 {
    margin: 0;
    font-size: .66rem;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    color: #5b6472;
}
.project-security-dashboard .pd-card-icon { color: var(--pd-info); font-size: .74rem; }
.project-security-dashboard .pd-card-body { padding: .45rem .65rem; }

/* Header */
.project-security-dashboard .pd-header-body {
    display: flex;
    align-items: center;
    gap: .5rem .75rem;
    padding: .42rem .7rem;
    width: 100%;
    flex-wrap: nowrap;
}
.project-security-dashboard .pd-header-id {
    display: flex;
    align-items: center;
    gap: .5rem;
    min-width: 0;
    flex: 1 1 auto;
}
.project-security-dashboard .pd-header-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 30px;
    height: 30px;
    border-radius: 8px;
    background: rgba(39, 169, 227, .12);
    color: var(--pd-info);
    font-size: .85rem;
    flex: 0 0 auto;
}
.project-security-dashboard .pd-header-title { font-size: .92rem; font-weight: 600; white-space: nowrap; }
.project-security-dashboard .pd-header-name {
    font-size: .8rem;
    color: var(--pd-muted);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    min-width: 0;
}
.project-security-dashboard .pd-header-badges { display: flex; align-items: center; gap: .35rem; flex: 0 0 auto; }
.project-security-dashboard .pd-header-actions { display: flex; align-items: center; gap: .35rem; margin-left: auto; flex: 0 0 auto; }

/* Buttons */
.project-security-dashboard .pd-btn {
    display: inline-flex;
    align-items: center;
    gap: .3rem;
    padding: .26rem .55rem;
    border-radius: 8px;
    border: 1px solid var(--pd-border);
    background: #fff;
    color: #3a3a3a;
    font-size: .74rem;
    font-weight: 500;
    text-decoration: none;
    white-space: nowrap;
    transition: background .15s ease, color .15s ease;
}
.project-security-dashboard .pd-btn:hover { background: #f5f7fa; color: #1f2733; text-decoration: none; }
.project-security-dashboard .pd-btn-info { border-color: rgba(39, 169, 227, .45); color: var(--pd-info); }
.project-security-dashboard .pd-btn-info:hover { background: rgba(39, 169, 227, .08); color: #16688c; }

/* Badges */
.project-security-dashboard .pd-badge {
    display: inline-flex;
    align-items: center;
    gap: .25rem;
    padding: .12rem .45rem;
    border-radius: 999px;
    border: 1px solid transparent;
    font-size: .67rem;
    font-weight: 600;
    line-height: 1.35;
    white-space: nowrap;
}
.project-security-dashboard .pd-badge-neutral { background: #eef1f5; color: #4b5563; border-color: #e2e6ec; }
.project-security-dashboard .pd-badge-info { background: rgba(39, 169, 227, .12); color: #16688c; border-color: rgba(39, 169, 227, .25); }
.project-security-dashboard .pd-badge-success { background: rgba(81, 163, 81, .13); color: #2f6b2f; border-color: rgba(81, 163, 81, .28); }
.project-security-dashboard .pd-badge-warning { background: rgba(255, 184, 72, .16); color: #8a5a00; border-color: rgba(255, 184, 72, .35); }
.project-security-dashboard .pd-badge-danger { background: rgba(237, 49, 57, .12); color: #a3161c; border-color: rgba(237, 49, 57, .28); }
.project-security-dashboard .pd-muted { color: var(--pd-muted); }

/* Overview */
.project-security-dashboard .pd-overview {
    display: grid;
    grid-template-columns: minmax(0, 5fr) minmax(0, 7fr);
    gap: .1rem 1.5rem;
}
.project-security-dashboard .pd-fields { display: grid; gap: .04rem; align-content: start; }
.project-security-dashboard .pd-fields-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .04rem 1.5rem; }
.project-security-dashboard .pd-field { display: flex; align-items: baseline; gap: .5rem; padding: .05rem 0; }
.project-security-dashboard .pd-field-label {
    flex: 0 0 auto;
    color: #6b7280;
    font-size: .75rem;
    display: inline-flex;
    align-items: center;
    gap: .3rem;
}
.project-security-dashboard .pd-field-label i { width: 12px; text-align: center; color: #9aa4b2; font-size: .68rem; }
.project-security-dashboard .pd-field-value {
    margin-left: auto;
    text-align: right;
    font-weight: 500;
    font-size: .77rem;
    overflow-wrap: anywhere;
    min-width: 0;
}

/* KPI strip */
.project-security-dashboard .pd-kpis {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: .5rem;
}
.project-security-dashboard .pd-kpi {
    display: flex;
    flex-direction: column;
    justify-content: center;
    gap: .05rem;
    background: #fff;
    border: 1px solid var(--pd-border);
    border-radius: 10px;
    box-shadow: 0 1px 2px rgba(16, 24, 40, .04);
    padding: .45rem .7rem;
    min-height: 58px;
}
.project-security-dashboard .pd-kpi-value { font-size: 1.3rem; font-weight: 700; line-height: 1.05; color: #1f2733; }
.project-security-dashboard .pd-kpi-label { font-size: .65rem; text-transform: uppercase; letter-spacing: .04em; color: #6b7280; }
.project-security-dashboard .pd-kpi-sub { font-size: .69rem; color: #6b7280; }
.project-security-dashboard .pd-kpi-danger .pd-kpi-value { color: var(--pd-danger); }
.project-security-dashboard .pd-kpi-warning .pd-kpi-value { color: #b9791a; }
.project-security-dashboard .pd-kpi-info .pd-kpi-value { color: #16688c; }
.project-security-dashboard .pd-kpi-success .pd-kpi-value { color: var(--pd-success); }

/* Posture grid */
.project-security-dashboard .pd-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .5rem; }
.project-security-dashboard .pd-grid > * { min-width: 0; }

/* Metric indicators */
.project-security-dashboard .pd-metrics { display: flex; flex-wrap: wrap; gap: .35rem 1.1rem; align-items: flex-end; }
.project-security-dashboard .pd-metric { display: flex; flex-direction: column; line-height: 1.05; }
.project-security-dashboard .pd-metric-num { font-size: 1.05rem; font-weight: 700; color: #1f2733; }
.project-security-dashboard .pd-metric-label { font-size: .62rem; text-transform: uppercase; letter-spacing: .03em; color: #6b7280; margin-top: .1rem; }
.project-security-dashboard .pd-metric-danger .pd-metric-num { color: var(--pd-danger); }
.project-security-dashboard .pd-metric-warning .pd-metric-num { color: #b9791a; }
.project-security-dashboard .pd-metric-success .pd-metric-num { color: var(--pd-success); }
.project-security-dashboard .pd-metric-info .pd-metric-num { color: #16688c; }

/* Key/value rows, chips and disclosure */
.project-security-dashboard .pd-kv { display: flex; justify-content: space-between; gap: .6rem; padding: .08rem 0; font-size: .77rem; }
.project-security-dashboard .pd-kv > span:first-child { color: #6b7280; flex: 0 0 auto; }
.project-security-dashboard .pd-kv > span:last-child { font-weight: 500; text-align: right; overflow-wrap: anywhere; min-width: 0; }
.project-security-dashboard .pd-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .72rem; }
.project-security-dashboard .pd-chip-wrap { display: flex; flex-wrap: wrap; gap: .25rem; }
.project-security-dashboard .pd-details { margin-top: .3rem; border-top: 1px dashed var(--pd-border); padding-top: .2rem; }
.project-security-dashboard .pd-details > summary {
    cursor: pointer;
    list-style: none;
    display: inline-flex;
    align-items: center;
    gap: .3rem;
    font-size: .7rem;
    color: #6b7280;
    user-select: none;
}
.project-security-dashboard .pd-details > summary::-webkit-details-marker { display: none; }
.project-security-dashboard .pd-details > summary:focus { outline: 2px solid rgba(39, 169, 227, .5); outline-offset: 2px; border-radius: 4px; }
.project-security-dashboard .pd-caret { font-size: .58rem; transition: transform .15s ease; }
.project-security-dashboard .pd-details[open] .pd-caret { transform: rotate(180deg); }
.project-security-dashboard .pd-details[open] > summary { margin-bottom: .2rem; }

/* Responsive */
@media (max-width: 1199.98px) {
    .project-security-dashboard .pd-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 991.98px) {
    .project-security-dashboard .pd-overview { grid-template-columns: 1fr; gap: .25rem 1.5rem; }
    .project-security-dashboard .pd-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .project-security-dashboard .pd-header-body { flex-wrap: wrap; }
    .project-security-dashboard .pd-header-actions { margin-left: 0; }
}
@media (max-width: 575.98px) {
    .project-security-dashboard .pd-grid,
    .project-security-dashboard .pd-kpis,
    .project-security-dashboard .pd-fields-2 { grid-template-columns: 1fr; }
    .project-security-dashboard .pd-field { flex-direction: column; gap: .05rem; }
    .project-security-dashboard .pd-field-value { margin-left: 0; text-align: left; }
    .project-security-dashboard .pd-kv { flex-direction: column; gap: .05rem; }
    .project-security-dashboard .pd-kv > span:last-child { text-align: left; }
}
</style>

<div class="project-security-dashboard">
<div class="row">
    <div class="col-12">
        <div class="pd-card pd-header">
            <div class="pd-header-body">
                <div class="pd-header-id">
                    <span class="pd-header-icon"><i class="fas fa-diagram-project"></i></span>
                    <span class="pd-header-title"><?= $t('ProjectUIDetail', 'Project Detail'); ?></span>
                    <span class="pd-header-name" title="<?= $escaper->escapeHtmlAttr((string) ($project['name'] ?? '')); ?>"><?= $escaper->escapeHtml((string) ($project['name'] ?? '')); ?></span>
                </div>
                <div class="pd-header-badges">
                    <span class="pd-badge pd-badge-neutral" title="<?= $t('ProjectUIProjectId', 'Project ID'); ?>"><i class="fas fa-hashtag"></i><?= (int) $id; ?></span>
                    <?= $dashBadge($project['lifecycle_stage'] ?? '', $lifecycleLabels, $lifecycleBadges); ?>
                </div>
                <div class="pd-header-actions">
                    <a href="../projects/management.php" class="pd-btn"><i class="fas fa-list"></i> <?= $t('ProjectUIManagement', 'Project Management'); ?></a>
                    <a href="../reports/security_posture.php?project_id=<?= (int) $id; ?>" class="pd-btn pd-btn-info"><i class="fas fa-shield-alt"></i> <?= $t('ProjectUISecurityPosture', 'Security Posture'); ?></a>
                    <a href="../reports/security_portfolio.php" class="pd-btn"><i class="fas fa-chart-bar"></i> <?= $t('ProjectUIPortfolio', 'Portfolio'); ?></a>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="pd-card">
            <div class="pd-card-head"><i class="fas fa-circle-info pd-card-icon"></i><h6><?= $t('ProjectUIOverview', 'Project Overview'); ?></h6></div>
            <div class="pd-card-body">
                <div class="pd-overview">
                    <div class="pd-fields">
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-user"></i><?= $t('ProjectUIProjectOwner', 'Project Owner'); ?></span>
                            <span class="pd-field-value"><?= $dashValue($ownerName((int) ($project['project_owner'] ?? 0))); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-user-gear"></i><?= $t('ProjectUITechnicalOwner', 'Technical Owner'); ?></span>
                            <span class="pd-field-value"><?= $dashValue($ownerName((int) ($project['technical_owner'] ?? 0))); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-briefcase"></i><?= $t('ProjectUIBusinessOwner', 'Business Owner'); ?></span>
                            <span class="pd-field-value"><?= $dashValue($ownerName((int) ($project['business_owner'] ?? 0))); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-building"></i><?= $t('ProjectUICenter', 'Center'); ?></span>
                            <span class="pd-field-value"><?= $dashValue($centerName((int) ($project['center_id'] ?? 0))); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-users"></i><?= $t('ProjectUITeam', 'Team'); ?></span>
                            <span class="pd-field-value"><?= $dashValue($teamName((int) ($project['team_id'] ?? 0))); ?></span>
                        </div>
                    </div>
                    <div class="pd-fields pd-fields-2">
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-diagram-project"></i><?= $t('ProjectUIProjectType', 'Project Type'); ?></span>
                            <span class="pd-field-value"><?= $dashValue($projectTypes[$project['project_type'] ?? ''] ?? ($project['project_type'] ?? '')); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-key"></i><?= $t('ProjectUIPrivilegedAccess', 'Privileged Access'); ?></span>
                            <span class="pd-field-value"><?= $dashBadge($project['privileged_access'] ?? '', $intakeLabels['privileged_access'], $intakeBadges['privileged_access']); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-calendar-check"></i><?= $t('ProjectUIPlannedGoLive', 'Planned Go-Live'); ?></span>
                            <span class="pd-field-value"><?= $dashValue($project['planned_go_live'] ?? ''); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-globe"></i><?= $t('ProjectUIInternetExposure', 'Internet Exposure'); ?></span>
                            <span class="pd-field-value"><?= $dashBadge($project['internet_exposure'] ?? '', $intakeLabels['internet_exposure'], $intakeBadges['internet_exposure']); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-gauge-high"></i><?= $t('ProjectUICriticality', 'Criticality'); ?></span>
                            <span class="pd-field-value"><?= $dashBadge($project['criticality'] ?? '', $intakeLabels['criticality'], $intakeBadges['criticality']); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-handshake"></i><?= $t('ProjectUIThirdParty', 'Third Party'); ?></span>
                            <span class="pd-field-value"><?= $dashBadge($project['third_party'] ?? '', $intakeLabels['third_party'], $intakeBadges['third_party']); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-cloud"></i><?= $t('ProjectUICloud', 'Cloud'); ?></span>
                            <span class="pd-field-value"><?= $dashBadge($project['cloud'] ?? '', $intakeLabels['cloud'], $intakeBadges['cloud']); ?></span>
                        </div>
                        <div class="pd-field">
                            <span class="pd-field-label"><i class="fas fa-robot"></i><?= $t('ProjectUIAiUsed', 'AI Used'); ?></span>
                            <span class="pd-field-value"><?= $dashBadge($project['ai_used'] ?? '', $intakeLabels['ai_used'], $intakeBadges['ai_used']); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <?php
            $kpiHighest = strtolower($highestRiskLevel);
            $kpiTotalClass = in_array($kpiHighest, ['high', 'very high', 'critical'], true) ? 'pd-kpi-danger'
                : ($kpiHighest === 'medium' ? 'pd-kpi-warning' : '');
        ?>
        <div class="pd-kpis">
            <div class="pd-kpi <?= $kpiTotalClass; ?>">
                <div class="pd-kpi-value"><?= (int) ($posture['risk']['count'] ?? 0); ?></div>
                <div class="pd-kpi-label"><?= $t('ProjectUITotalRisks', 'Total Risks'); ?></div>
                <div class="pd-kpi-sub"><?= $highestRiskLevel !== '' ? $t('ProjectUIHighest', 'Highest') . ': ' . $escaper->escapeHtml($riskLevelLabels[strtolower($highestRiskLevel)] ?? strtoupper($highestRiskLevel)) : $t('ProjectUINoRisks', 'No risks'); ?></div>
            </div>
            <div class="pd-kpi pd-kpi-info">
                <div class="pd-kpi-value"><?= (float) ($posture['risk']['current_risk_total'] ?? 0); ?></div>
                <div class="pd-kpi-label"><?= $t('ProjectUICurrentRiskTotal', 'Current Risk Total'); ?></div>
                <div class="pd-kpi-sub"><?= $t('ProjectUIStoredCanonicalScore', 'Stored canonical score'); ?></div>
            </div>
            <div class="pd-kpi pd-kpi-info">
                <div class="pd-kpi-value"><?= (float) ($posture['risk']['target_risk_total'] ?? 0); ?></div>
                <div class="pd-kpi-label"><?= $t('ProjectUITargetRiskTotal', 'Target Risk Total'); ?></div>
                <div class="pd-kpi-sub"><?= $t('ProjectUIStoredCanonicalScore', 'Stored canonical score'); ?></div>
            </div>
            <div class="pd-kpi">
                <div class="pd-kpi-value"><?= (int) ($posture['ce']['planned_controls'] ?? 0); ?></div>
                <div class="pd-kpi-label"><?= $t('ProjectUIPlannedControls', 'Planned Controls'); ?></div>
                <div class="pd-kpi-sub"><?= $t('ProjectUIRisksWithCurrentCe', 'Risks with Current CE'); ?>: <?= (int) ($posture['ce']['risks_with_current_ce'] ?? 0); ?></div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="pd-grid">
            <section class="pd-card">
                <div class="pd-card-head"><i class="fas fa-shield-halved pd-card-icon"></i><h6><?= $t('ProjectUIClassification', 'Classification'); ?></h6></div>
                <div class="pd-card-body">
                    <div class="pd-kv"><span><?= $t('ProjectUIEffective', 'Effective'); ?></span><span><?= $dashBadge($project['security_classification'] ?? '', $classificationLabels, $classificationBadges); ?></span></div>
                    <?php if (!empty($project['classification_points'])): ?>
                        <div class="pd-kv"><span><?= $t('ProjectUIPoints', 'Points'); ?></span><span><?= (int) $project['classification_points']; ?></span></div>
                    <?php endif; ?>
                    <details class="pd-details">
                        <summary><i class="fas fa-chevron-down pd-caret"></i> <?= $t('ProjectUIDetails', 'Details'); ?></summary>
                        <div class="pd-kv"><span><?= $t('ProjectUISource', 'Source'); ?></span><span><?= $escaper->escapeHtml($classificationSource); ?></span></div>
                        <?php if (!empty($project['classification_calculated'])): ?>
                            <div class="pd-kv"><span><?= $t('ProjectUICalculated', 'Calculated'); ?></span><span><?= $escaper->escapeHtml(strtoupper((string) $project['classification_calculated'])); ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($project['classification_override'])): ?>
                            <div class="pd-kv"><span><?= $t('ProjectUIOverride', 'Override'); ?></span><span><?= $escaper->escapeHtml(strtoupper((string) $project['classification_override'])); ?></span></div>
                            <div class="pd-kv"><span><?= $t('ProjectUIReason', 'Reason'); ?></span><span><?= $dashValue($project['classification_override_reason'] ?? ''); ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($project['classification_config_fingerprint'])): ?>
                            <div class="pd-kv"><span><?= $t('ProjectUIFingerprint', 'Fingerprint'); ?></span><span class="pd-mono" title="<?= $escaper->escapeHtmlAttr((string) $project['classification_config_fingerprint']); ?>"><?= $escaper->escapeHtml(substr((string) $project['classification_config_fingerprint'], 0, 16) . '…'); ?></span></div>
                        <?php endif; ?>
                    </details>
                </div>
            </section>

            <section class="pd-card">
                <div class="pd-card-head"><i class="fas fa-clipboard-check pd-card-icon"></i><h6><?= $t('ProjectUICompliance', 'Compliance'); ?></h6></div>
                <div class="pd-card-body">
                    <?php $compFail = (int) ($posture['compliance']['finalized_fail'] ?? 0); ?>
                    <div class="pd-metrics">
                        <div class="pd-metric <?= $compFail > 0 ? 'pd-metric-danger' : 'pd-metric-success'; ?>">
                            <div class="pd-metric-num"><?= $compFail; ?></div>
                            <div class="pd-metric-label"><?= $t('ProjectUIFinalizedFailures', 'Finalized Failures'); ?></div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="pd-card">
                <div class="pd-card-head"><i class="fas fa-magnifying-glass-chart pd-card-icon"></i><h6><?= $t('ProjectUIFindings', 'Findings'); ?></h6></div>
                <div class="pd-card-body">
                    <?php $critOpen = (int) ($posture['findings']['critical_open'] ?? 0); $highOpen = (int) ($posture['findings']['high_open'] ?? 0); $overdue = (int) ($posture['findings']['overdue'] ?? 0); ?>
                    <div class="pd-metrics">
                        <div class="pd-metric <?= $critOpen > 0 ? 'pd-metric-danger' : ''; ?>">
                            <div class="pd-metric-num"><?= $critOpen; ?></div>
                            <div class="pd-metric-label"><?= $t('ProjectUICriticalOpen', 'Critical Open'); ?></div>
                        </div>
                        <div class="pd-metric <?= $highOpen > 0 ? 'pd-metric-warning' : ''; ?>">
                            <div class="pd-metric-num"><?= $highOpen; ?></div>
                            <div class="pd-metric-label"><?= $t('ProjectUIHighOpen', 'High Open'); ?></div>
                        </div>
                        <div class="pd-metric <?= $overdue > 0 ? 'pd-metric-danger' : ''; ?>">
                            <div class="pd-metric-num"><?= $overdue; ?></div>
                            <div class="pd-metric-label"><?= $t('ProjectUIOverdue', 'Overdue'); ?></div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="pd-card">
                <div class="pd-card-head"><i class="fas fa-door-closed pd-card-icon"></i><h6><?= $t('ProjectUISecurityGate', 'Security Gate'); ?></h6></div>
                <div class="pd-card-body">
                    <?php $gateStatus = (string) (($posture['gate']['derived_status'] ?? '') ?: ($posture['gate']['state'] ?? $t('ProjectUINoGate', 'no gate'))); ?>
                    <div class="pd-kv"><span><?= $t('ProjectUIState', 'State'); ?></span><span><span class="pd-badge <?= $statusBadge($gateStatus); ?>"><?= $escaper->escapeHtml($gateStatus); ?></span><?= !empty($posture['gate']['stale']) ? ' <span class="pd-badge pd-badge-warning">' . $t('ProjectUIStale', 'stale') . '</span>' : ''; ?></span></div>
                    <details class="pd-details">
                        <summary><i class="fas fa-chevron-down pd-caret"></i> <?= $t('ProjectUIDetails', 'Details'); ?></summary>
                        <div class="pd-kv"><span><?= $t('ProjectUILastDecision', 'Last Decision'); ?></span><span><?= $dashValue($posture['gate']['decision'] ?? ''); ?></span></div>
                        <div class="pd-kv"><span><?= $t('ProjectUILatestEvaluation', 'Latest Evaluation'); ?></span><span><?= $dashValue($posture['gate']['latest_overall'] ?? ''); ?></span></div>
                    </details>
                </div>
            </section>

            <section class="pd-card">
                <div class="pd-card-head"><i class="fas fa-eye pd-card-icon"></i><h6><?= $t('ProjectUISecurityMonitoring', 'Security Monitoring'); ?></h6></div>
                <div class="pd-card-body">
                    <?php if (($posture['monitoring'] ?? null) !== null): ?>
                        <div class="pd-kv"><span><?= $t('ProjectUIStatus', 'Status'); ?></span><span><span class="pd-badge <?= $statusBadge($posture['monitoring']['status'] ?? ''); ?>"><?= $escaper->escapeHtml((string) ($posture['monitoring']['status'] ?? '')); ?></span></span></div>
                        <details class="pd-details">
                            <summary><i class="fas fa-chevron-down pd-caret"></i> <?= $t('ProjectUIDetails', 'Details'); ?></summary>
                            <div class="pd-kv"><span><?= $t('ProjectUILastReviewed', 'Last Reviewed'); ?></span><span><?= $dashValue($posture['monitoring']['last_reviewed_at'] ?? ''); ?></span></div>
                            <div class="pd-kv"><span><?= $t('ProjectUINextReviewDue', 'Next Review Due'); ?></span><span><?= $dashValue($posture['monitoring']['next_review_due'] ?? ''); ?><?= !empty($posture['monitoring']['review_overdue']) ? ' <span class="pd-badge pd-badge-danger">' . $t('ProjectUIOverdueBadge', 'overdue') . '</span>' : ''; ?></span></div>
                        </details>
                    <?php else: ?>
                        <span class="pd-muted"><?= $t('ProjectUINotMonitored', 'Not monitored.'); ?></span>
                    <?php endif; ?>
                </div>
            </section>

            <section class="pd-card">
                <div class="pd-card-head"><i class="fas fa-rotate pd-card-icon"></i><h6><?= $t('ProjectUIReassessment', 'Reassessment'); ?></h6></div>
                <div class="pd-card-body">
                    <?php $reassByStatus = (array) ($posture['reassessment']['by_status'] ?? []); ?>
                    <?php if ($reassByStatus): ?>
                        <?php foreach ($reassByStatus as $st => $cnt): ?>
                            <div class="pd-kv"><span><?= $escaper->escapeHtml((string) $st); ?></span><span><?= (int) $cnt; ?></span></div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <span class="pd-muted"><?= $t('ProjectUINoReassessments', 'No reassessments.'); ?></span>
                    <?php endif; ?>
                </div>
            </section>

            <section class="pd-card">
                <div class="pd-card-head"><i class="fas fa-user-shield pd-card-icon"></i><h6><?= $t('ProjectUIProfiles', 'Profiles'); ?></h6></div>
                <div class="pd-card-body">
                    <?php $profiles = (array) ($posture['profiles'] ?? []); ?>
                    <?php if ($profiles): ?>
                        <div class="pd-chip-wrap">
                            <?php foreach ($profiles as $profile): ?>
                                <span class="pd-badge pd-badge-info"><?= $escaper->escapeHtml((string) $profile); ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <span class="pd-muted"><?= $t('ProjectUINoProfiles', 'No security profiles assigned.'); ?></span>
                    <?php endif; ?>
                </div>
            </section>

            <section class="pd-card">
                <div class="pd-card-head"><i class="fas fa-scale-balanced pd-card-icon"></i><h6><?= $t('ProjectUIReconciliation', 'Reconciliation'); ?></h6></div>
                <div class="pd-card-body">
                    <?php $recByState = (array) ($posture['reconciliation']['by_state'] ?? []); ?>
                    <?php if ($recByState): ?>
                        <?php foreach ($recByState as $st => $cnt): ?>
                            <div class="pd-kv"><span><?= $escaper->escapeHtml((string) $st); ?></span><span><?= (int) $cnt; ?></span></div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <span class="pd-muted"><?= $t('ProjectUINoReconciliations', 'No reconciliations.'); ?></span>
                    <?php endif; ?>
                </div>
            </section>

            <section class="pd-card">
                <div class="pd-card-head"><i class="fas fa-sliders pd-card-icon"></i><h6><?= $t('ProjectUIControlsCeDetails', 'Controls / CE Details'); ?></h6></div>
                <div class="pd-card-body">
                    <div class="pd-metrics">
                        <div class="pd-metric">
                            <div class="pd-metric-num"><?= (int) ($posture['ce']['risks_with_current_ce'] ?? 0); ?></div>
                            <div class="pd-metric-label"><?= $t('ProjectUIRisksWithCurrentCe', 'Risks with Current CE'); ?></div>
                        </div>
                        <div class="pd-metric pd-metric-info">
                            <div class="pd-metric-num"><?= ($posture['ce']['avg_operating_ce'] ?? null) !== null ? (string) round((float) $posture['ce']['avg_operating_ce'], 4) : $t('ProjectUINotAvailable', 'n/a'); ?></div>
                            <div class="pd-metric-label"><?= $t('ProjectUIAvgOperatingCe', 'Avg Operating CE'); ?></div>
                        </div>
                        <div class="pd-metric">
                            <div class="pd-metric-num"><?= (int) ($posture['ce']['planned_controls'] ?? 0); ?></div>
                            <div class="pd-metric-label"><?= $t('ProjectUIPlannedControls', 'Planned Controls'); ?></div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </div>
</div>
</div>

<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header">
                <div class="d-flex justify-content-between align-items-center">
                    <h6 class="card-title m-b-0"><?= $t('ProjectUISecurityRisks', 'Security Risks'); ?></h6>
                    <?php if ($canUpdateProject): ?>
                        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addSecurityRiskModal"><i class="fas fa-plus"></i> <?= $t('ProjectUIAddSecurityRisk', 'Add Security Risk'); ?></button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <form method="get" action="" class="mb-2">
                    <input type="hidden" name="id" value="<?= (int) $id; ?>">
                    <div class="row">
                        <div class="col-md-2 mb-1">
                            <select name="risk_level" class="form-control form-control-sm">
                                <option value=""><?= $t('ProjectUIRiskLevelAll', 'Risk Level (All)'); ?></option>
                                <option value="low" <?= $riskFilters['risk_level'] === 'low' ? 'selected' : ''; ?>><?= $t('ProjectUIRiskLevelLow', 'Low'); ?></option>
                                <option value="medium" <?= $riskFilters['risk_level'] === 'medium' ? 'selected' : ''; ?>><?= $t('ProjectUIRiskLevelMedium', 'Medium'); ?></option>
                                <option value="high" <?= $riskFilters['risk_level'] === 'high' ? 'selected' : ''; ?>><?= $t('ProjectUIRiskLevelHigh', 'High'); ?></option>
                                <option value="very high" <?= $riskFilters['risk_level'] === 'very high' ? 'selected' : ''; ?>><?= $t('ProjectUIRiskLevelVeryHigh', 'Very High'); ?></option>
                            </select>
                        </div>
                        <div class="col-md-2 mb-1">
                            <input type="text" name="risk_status" class="form-control form-control-sm" placeholder="<?= $t('ProjectUIRiskStatus', 'Risk Status'); ?>" value="<?= $escaper->escapeHtml($riskFilters['status']); ?>">
                        </div>
                        <div class="col-md-2 mb-1">
                            <select name="treatment_status" class="form-control form-control-sm">
                                <option value=""><?= $t('ProjectUITreatmentAll', 'Treatment (All)'); ?></option>
                                <?php foreach ($treatmentLabels as $ts => $tsLabel): ?>
                                    <option value="<?= $ts; ?>" <?= $riskFilters['treatment_status'] === $ts ? 'selected' : ''; ?>><?= $tsLabel; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-1">
                            <button type="submit" class="btn btn-sm btn-info"><i class="fas fa-filter"></i> <?= $t('ProjectUIFilter', 'Filter'); ?></button>
                            <?php if (array_filter($riskFilters)): ?>
                                <a href="detail.php?id=<?= (int) $id; ?>" class="btn btn-sm btn-secondary"><i class="fas fa-times"></i> <?= $t('ProjectUIClear', 'Clear'); ?></a>
                            <?php endif; ?>
                        </div>
                    </div>
                </form>
                <table class="table table-bordered table-striped table-sm">
                    <thead>
                    <tr>
                        <th><?= $t('ProjectUIRisk', 'Risk'); ?></th><th><?= $t('ProjectUISubject', 'Subject'); ?></th><th><?= $t('ProjectUIInherent', 'Inherent'); ?></th><th><?= $t('ProjectUICurrent', 'Current'); ?></th><th><?= $t('ProjectUITarget', 'Target'); ?></th><th><?= $t('ProjectUICurrentCe', 'Current CE'); ?></th><th><?= $t('ProjectUITargetCe', 'Target CE'); ?></th><th><?= $t('ProjectUITreatment', 'Treatment'); ?></th><th><?= $t('ProjectUIStatus', 'Status'); ?></th><th><?= $t('ProjectUIActions', 'Actions'); ?></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($projectRisks)): ?>
                        <tr><td colspan="10" class="text-center text-muted"><?= $t('ProjectUINoLinkedRisks', 'No security risks linked to this project.'); ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($projectRisks as $r): ?>
                        <tr>
                            <td>#<?= (int) $r['risk_id']; ?></td>
                            <td><?= $escaper->escapeHtml((string) $r['subject']); ?></td>
                            <td><?php $inherentLevel = strtolower((string) map_score_to_level((string) ($r['inherent_risk'] ?? ''))); ?><?= $escaper->escapeHtml($riskLevelLabels[$inherentLevel] ?? strtoupper($inherentLevel)); ?></td>
                            <td><?php $currentLevel = strtolower((string) $r['current_risk_level']); ?><?= $escaper->escapeHtml($riskLevelLabels[$currentLevel] ?? strtoupper($currentLevel)); ?></td>
                            <td><?php $targetLevel = strtolower((string) $r['target_risk_level']); ?><?= $escaper->escapeHtml($riskLevelLabels[$targetLevel] ?? strtoupper($targetLevel)); ?></td>
                            <td><?= $r['current_ce_l'] !== null ? $escaper->escapeHtml((string) $r['current_ce_l']) . '%' : ''; ?></td>
                            <td><?= $r['target_ce_l'] !== null ? $escaper->escapeHtml((string) $r['target_ce_l']) . '%' : ''; ?></td>
                            <td><?php $treatmentRaw = (string) ($r['treatment_status'] ?: $r['treatment_strategy']); ?><?= $escaper->escapeHtml($treatmentLabels[$treatmentRaw] ?? $treatmentRaw); ?></td>
                            <td><?= $escaper->escapeHtml((string) $r['status']); ?></td>
                            <td>
                                <a href="../management/view.php?id=<?= (int) $r['risk_id']; ?>" class="btn btn-sm btn-outline-secondary" title="<?= $t('ProjectUIViewInRiskManagement', 'View in Risk Management'); ?>"><i class="fas fa-eye"></i></a>
                                <?php if ($canUpdateProject): ?>
                                    <form method="post" action="" class="d-inline" onsubmit="return confirm('<?= $escaper->escapeJs($t('ProjectUIUnlinkConfirm', 'Unlink this risk from the project? The risk will remain in Risk Management.')); ?>');">
                                        <input type="hidden" name="pr_unlink" value="1">
                                        <input type="hidden" name="risk_id" value="<?= (int) $r['risk_id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="<?= $t('ProjectUIUnlink', 'Unlink'); ?>"><i class="fas fa-unlink"></i></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php if (!empty($r['controls'])): ?>
                            <tr>
                                <td></td>
                                <td colspan="9" class="text-muted small">
                                    <strong><?= $t('ProjectUIControls', 'Controls:'); ?></strong>
                                    <?php foreach ($r['controls'] as $ctl): ?>
                                        <span class="badge badge-light"><?= $escaper->escapeHtml((string) ($ctl['short_name'] ?: ('C-' . $ctl['control_id']))); ?>
                                            (<?= $escaper->escapeHtml((string) $ctl['status']); ?><?= $ctl['ce_operating_percent'] !== null ? ', OCE ' . round((float) $ctl['ce_operating_percent'], 2) : ''; ?>)</span>
                                    <?php endforeach; ?>
                                </td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="text-muted small"><?= $t('ProjectUIValuesReadOnlyNote', 'Values are read from the canonical Risk/Control/CE/Treatment engine — the project layer never recalculates them.'); ?></div>
            </div>
        </div>
    </div>
</div>

<?php if ($canUpdateProject): ?>
<div class="modal fade" id="addSecurityRiskModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= $t('ProjectUIAddSecurityRisk', 'Add Security Risk'); ?></h5>
                <button type="button" class="close" data-bs-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <ul class="nav nav-tabs" role="tablist">
                    <li class="nav-item"><a class="nav-link active" data-bs-toggle="tab" href="#pr-create-tab"><?= $t('ProjectUICreateNewRisk', 'Create New Risk'); ?></a></li>
                    <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#pr-link-tab"><?= $t('ProjectUILinkExistingRisk', 'Link Existing Risk'); ?></a></li>
                </ul>
                <div class="tab-content pt-3">
                    <div class="tab-pane fade show active" id="pr-create-tab">
                        <form method="post" action="">
                            <input type="hidden" name="pr_create" value="1">
                            <div class="form-group">
                                <label><?= $t('ProjectUISubject', 'Subject'); ?> <span class="text-danger">*</span></label>
                                <input type="text" name="subject" class="form-control" required>
                            </div>
                            <div class="form-group">
                                <label><?= $t('ProjectUIOwner', 'Owner'); ?></label>
                                <select name="owner" class="form-control">
                                    <option value=""><?= $t('ProjectUIProjectDefault', 'Project default'); ?></option>
                                    <?php foreach (project_risk_owner_options($uid) as $o): ?>
                                        <option value="<?= (int) $o['id']; ?>"><?= $escaper->escapeHtml($o['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label><?= $t('ProjectUINotes', 'Notes'); ?></label>
                                <textarea name="notes" class="form-control" rows="2"></textarea>
                            </div>
                            <div class="text-muted small"><?= $t('ProjectUIRiskCreatedNote', 'The risk is created through the canonical Risk engine (no duplicate scoring/CE).'); ?></div>
                            <div class="mt-3"><button type="submit" class="btn btn-primary"><?= $t('ProjectUICreateAndLinkRisk', 'Create & Link Risk'); ?></button></div>
                        </form>
                    </div>
                    <div class="tab-pane fade" id="pr-link-tab">
                        <form method="post" action="">
                            <input type="hidden" name="pr_link" value="1">
                            <div class="form-group">
                                <label><?= $t('ProjectUIRiskId', 'Risk ID'); ?></label>
                                <input type="number" name="risk_id" class="form-control" min="1" required>
                                <small class="form-text text-muted"><?= $t('ProjectUIRiskIdHelp', 'Enter an existing Risk ID within your scope (Risk subjects are encrypted; search by ID).'); ?></small>
                            </div>
                            <div class="form-group">
                                <label><?= $t('ProjectUIRelationshipType', 'Relationship Type'); ?></label>
                                <select name="relationship_type" class="form-control">
                                    <option value="linked"><?= $t('ProjectUIRelationshipLinked', 'Linked'); ?></option>
                                    <option value="inherited"><?= $t('ProjectUIRelationshipInherited', 'Inherited'); ?></option>
                                    <option value="project_specific"><?= $t('ProjectUIRelationshipProjectSpecific', 'Project Specific'); ?></option>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-primary"><?= $t('ProjectUILinkRisk', 'Link Risk'); ?></button>
                        </form>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $t('ProjectUIClose', 'Close'); ?></button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-body">
                <a href="../reports/security_posture.php?project_id=<?= (int) $id; ?>" class="btn btn-outline-info"><i class="fas fa-shield-alt"></i> <?= $t('ProjectUIFullSecurityPosture', 'Full Security Posture'); ?></a>
                <a href="../reports/security_portfolio.php" class="btn btn-outline-secondary"><i class="fas fa-chart-bar"></i> <?= $t('ProjectUIPortfolio', 'Portfolio'); ?></a>
                <a href="../projects/management.php" class="btn btn-outline-secondary"><i class="fas fa-arrow-left"></i> <?= $t('ProjectUIBackToManagement', 'Back to Project Management'); ?></a>
            </div>
        </div>
    </div>
</div>

<?php render_footer(); ?>