<?php
	/* This Source Code Form is subject to the terms of the Mozilla Public
	* License, v. 2.0. If a copy of the MPL was not distributed with this
	* file, You can obtain one at http://mozilla.org/MPL/2.0/. */


    require_once(realpath(__DIR__ . '/require_admin.php'));
	require_once(realpath(__DIR__ . '/../includes/org_scope.php'));
	require_once(realpath(__DIR__ . '/../includes/risk_delete_integrity.php'));
	require_once(realpath(__DIR__ . '/../includes/delete_risks_filters.php'));
	// Render the header and sidebar
	require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
	render_header_and_sidebar(['datatables', 'multiselect', 'CUSTOM:common.js'], ['check_admin' => true], required_localization_keys: ['GenericDeleteItemConfirmation']);

	$team_filter_param = $_GET['team_id'] ?? [];
	if (!is_array($team_filter_param)) {
		$team_filter_param = $team_filter_param === '' ? [] : [$team_filter_param];
	}
	$team_filter_ids = array_values(array_unique(array_filter(array_map('intval', $team_filter_param))));

	$org_selection = org_scope_selection_from_request($_GET);
	$org_validation = ['valid' => true, 'errors' => [], 'team_ids' => []];
	$raw_org_block = isset($_GET['org_block_id']) ? trim((string)$_GET['org_block_id']) : '';
	$org_root_invalid = $org_selection['present']
		&& $raw_org_block !== ''
		&& $raw_org_block !== 'unresolved'
		&& !ctype_digit($raw_org_block);

	if ($org_selection['present']) {
		$org_validation = org_scope_validate_selection(
			$org_selection['tokens'],
			$org_selection['block_id'],
			$org_selection['unresolved']
		);
		if (!empty($org_selection['incomplete_hierarchy'])) {
			$org_validation['valid'] = false;
			$org_validation['team_ids'] = [];
			$org_validation['errors'][] = 'A Division is required for Center/Department selection.';
		}
		if ($org_root_invalid) {
			$org_validation['valid'] = false;
			$org_validation['team_ids'] = [];
			$org_validation['errors'][] = 'Invalid Division selection.';
		}
		if (!$org_validation['valid']) {
			$org_validation['team_ids'] = [];
		}
	}

	$org_units = $_GET['org_units'] ?? [];
	if (!is_array($org_units)) {
		$org_units = $org_units === '' ? [] : [$org_units];
	}
	$org_units = array_values(array_filter(array_map('strval', $org_units), static function ($unit) {
		return (bool) preg_match('/^(center|direct):\d+$/', trim($unit));
	}));
	foreach ($org_selection['center_ids'] as $center_id) {
		$org_units[] = 'center:' . (int)$center_id;
	}
	foreach ($org_selection['direct_team_ids'] as $team_id) {
		$org_units[] = 'direct:' . (int)$team_id;
	}
	// If a Department URL is supplied with a Division but without its parent
	// Center, infer the Center for display/round-trip only. Resolution still
	// uses the explicit Department token.
	if (!empty($org_selection['department_ids'])) {
		$db_org = db_open();
		try {
			$dept_ids = array_values(array_unique(array_map('intval', $org_selection['department_ids'])));
			$placeholders = implode(',', array_fill(0, count($dept_ids), '?'));
			$stmt_org = $db_org->prepare("SELECT DISTINCT center_id FROM team WHERE value IN ({$placeholders}) AND center_id > 0");
			$stmt_org->execute($dept_ids);
			foreach ($stmt_org->fetchAll(PDO::FETCH_COLUMN) ?: [] as $center_id) {
				$org_units[] = 'center:' . (int)$center_id;
			}
		} finally {
			db_close($db_org);
		}
	}
	$org_units = array_values(array_unique($org_units));

	$delete_risk_filters = [
		'team_id' => $team_filter_ids,
		'org_filter_active' => $org_selection['present'],
		'org_validation' => $org_validation,
		'resolved_team_id' => $org_validation['valid'] ? $org_validation['team_ids'] : [],
		'org_block_id' => $org_selection['block_id'],
		'org_all_division' => $org_selection['all_division'],
		'org_unresolved' => $org_selection['unresolved'],
		'org_units' => $org_units,
		'org_center_ids' => $org_selection['center_ids'],
		'org_direct_team_ids' => $org_selection['direct_team_ids'],
		'org_department_ids' => $org_selection['department_ids'],
		'regulation' => isset($_GET['regulation']) ? (int)$_GET['regulation'] : 0,
		'risk_id' => isset($_GET['risk_id']) ? trim((string)$_GET['risk_id']) : '',
		'page' => isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1,
	];

	// Check if risks were deleted
	if (isset($_POST['delete_risks']) && isset($_POST['risks'])) {

		$posted_risks = $_POST['risks'];
		if (!is_array($posted_risks)) {
			$posted_risks = [$posted_risks];
		}
		$posted_risks = array_values(array_unique(array_filter(array_map('intval', $posted_risks))));

		if (empty($posted_risks)) {
			set_alert(true, "bad", "Please select at least one Risk to delete.");
		} else {
			// The transaction re-locks and revalidates every posted ID against
			// the current organizational filter and RBAC scope before deletion.
			$delete_result = delete_risks_transactional_result(
				$posted_risks,
				$delete_risk_filters,
				(int)($_SESSION['uid'] ?? 0)
			);

			switch ($delete_result['status']) {
				case 'COMPLETED':
					set_alert(true, "good", $lang['RisksDeletedSuccessfully']);
					break;
				case 'DELETED_AUDIT_PENDING':
					set_alert(true, "bad", "Risks were deleted, but the Audit Trail is pending. Deletion job #"
						. (int)$delete_result['job_id'] . ". Use the retry procedure before closing the incident.");
					break;
				case 'DELETED_CLEANUP_PENDING':
					set_alert(true, "bad", "Risks were deleted, but cleanup is incomplete. Deletion job #"
						. (int)$delete_result['job_id'] . ". Use the retry procedure before closing the incident.");
					break;
				case 'IN_PROGRESS':
					set_alert(true, "bad", "Risks were deleted. Audit/cleanup is already being finalized by another process for deletion job #"
						. (int)$delete_result['job_id'] . ". Check Admin → Risk Deletion Recovery Jobs for the final status.");
					break;
				case 'BLOCKED_DEPENDENCIES':
					set_alert(true, "bad", implode(' ', $delete_result['errors']));
					break;
				case 'REJECTED_SCOPE':
					set_alert(true, "bad", implode(' ', $delete_result['errors']));
					break;
				default:
					set_alert(true, "bad", $lang['ThereWasAProblemDeletingTheRisk']);
					break;
			}
		}
	}

	$delete_risks_form_action = 'delete_risks.php';
	$delete_risks_query = [];
	if ($delete_risk_filters['org_filter_active']) {
		if (!empty($delete_risk_filters['org_unresolved'])) {
			$delete_risks_query['org_unresolved'] = 1;
		} elseif (!empty($delete_risk_filters['org_all_division'])) {
			$delete_risks_query['org_block_id'] = (int)$delete_risk_filters['org_block_id'];
			$delete_risks_query['org_all_division'] = 1;
		} else {
			if (!empty($delete_risk_filters['org_block_id'])) {
				$delete_risks_query['org_block_id'] = (int)$delete_risk_filters['org_block_id'];
			}
			if (!empty($delete_risk_filters['org_units'])) {
				$delete_risks_query['org_units'] = $delete_risk_filters['org_units'];
			}
			if (!empty($delete_risk_filters['org_department_ids'])) {
				$delete_risks_query['org_department_ids'] = $delete_risk_filters['org_department_ids'];
			}
		}
	} elseif (!empty($delete_risk_filters['team_id'])) {
		$delete_risks_query['team_id'] = $delete_risk_filters['team_id'];
	}
	if ($delete_risk_filters['regulation'] > 0) {
		$delete_risks_query['regulation'] = $delete_risk_filters['regulation'];
	}
	if ($delete_risk_filters['risk_id'] !== '') {
		$delete_risks_query['risk_id'] = $delete_risk_filters['risk_id'];
	}
	if ($delete_risk_filters['page'] > 1) {
		$delete_risks_query['page'] = $delete_risk_filters['page'];
	}
	if (!empty($delete_risks_query)) {
		$delete_risks_form_action .= '?' . http_build_query($delete_risks_query);
	}

?>
<div class="row bg-white">
	<div class="col-12">
		<div>
			<div class="card-body my-2 border d-flex align-items-center alert alert-danger" role="alert">
				 <?= $escaper->escapeHtml($lang['DeletedRisksCannotBeRecovered']); ?>
			</div>
	<?php
				render_delete_risk_filters_hierarchical($delete_risk_filters);
	?>
			<div class="mb-2 text-end">
				<a href="deletion_jobs.php" class="btn btn-sm btn-outline-secondary">Deletion recovery jobs</a>
			</div>
			<form id="delete_risks" method="post" action="<?= $escaper->escapeHtml($delete_risks_form_action) ?>" class='card-body my-2 border'>
				<input type="hidden" name="delete_risks"/>
				<div class="btn-group float-end" role="group">
					<button data-sr-role='dt-settings' data-sr-target='zero_config' type="button" class="btn btn-submit btn-delete d-inline-flex align-items-center gap-2 lh-1">
						<span><?= $escaper->escapeHtml($lang['Delete']); ?></span>
					</button>
				</div>
	<?php 
				get_delete_risk_table($delete_risk_filters); 
	?>
			</form>
		</div>
	</div>
</div>
<style type="text/css">
	/* Keep grouped organizational options visually readable. */
	div.multiselect-container.dropdown-menu .multiselect-option.multiselect-group-option-indented {
		padding-left: 2rem;
	}
	/* Light gray background on each Center row so groups are easy to spot. */
	div.multiselect-container.dropdown-menu .multiselect-group {
		background-color: var(--bs-tertiary-bg);
		color: var(--bs-body-color);
	}
	/* Slightly darker gray when hovering a Center row. */
	div.multiselect-container.dropdown-menu .multiselect-group:hover {
		background-color: var(--bs-secondary-bg);
	}
	/* Keep long team names readable in the narrow filter column. */
	div.multiselect-container.dropdown-menu {
		min-width: 260px;
	}
</style>
<script type='text/javascript'>
	function checkAll(bx) {
		var table = document.getElementById('zero_config');
		if (!table) return;
		var cbs = table.querySelectorAll('input[name="risks[]"]');
		for (var i = 0; i < cbs.length; i++) {
			cbs[i].checked = bx.checked;
		}
	}
	$(function() {
		// The server now paginates the result set. DataTables is kept only for
		// sorting the currently displayed page, not for client-side paging.
		$('#zero_config').DataTable({
			// This table is rendered and paginated by the server. Override the
			// global DataTables server-side default so it does not try to use a
			// null Ajax URL, which replaces the rows with a permanent
			// "Loading..." placeholder.
			paging: false,
			info: false,
			searching: false,
			processing: false,
			serverSide: false,
			order: [[1, 'asc']],
			columnDefs: [{'targets': 0, 'orderable': false}],
		});

		$('.btn-delete').on('click', function () {

			// if no checkboxes are checked, show an alert
			if (!$('[name="risks[]"]:checked').length) {

				showAlertFromMessage("<?= $escaper->escapeHtml($lang['PleaseSelectAtLeastOneRiskToDelete']) ?>", false);

			// if checkboxes are checked, show a confirmation dialog
			} else {

				confirm(_lang['GenericDeleteItemConfirmation'], () => $('#delete_risks').trigger('submit'));

			}

		});

	});
</script>
<?php
    // Render the footer of the page. Please don't put code after this part.
    render_footer();
?>