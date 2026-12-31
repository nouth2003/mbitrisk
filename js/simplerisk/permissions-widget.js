
/**
 * Permissions widget — two modes:
 *   MODE 1 (initializing): child → parent aggregation only; never push parent state to children.
 *   MODE 2 (user change): parent → children OR child → parent aggregation.
 */

var permissionsWidgetInitializing = false;

/** PHP/API returns admin/default as "0"|"1" strings — avoid JS truthy "0" bug. */
function isFlagOn(value) {
	return value === 1 || value === "1" || value === true;
}

function isPermissionsWidgetInitializing() {
	return permissionsWidgetInitializing;
}

function find_permission_checkbox(permissionId) {
	var id = String(permissionId);
	var $cb = $(".permissions-widget input.permission[data-permission-id='" + id + "']");
	if (!$cb.length) {
		$cb = $(".permissions-widget input.permission[value='" + id + "']");
	}
	return $cb;
}

/**
 * @param {JQuery|undefined} $root
 * @returns {string[]}
 */
function getCheckedPermissionIds($root) {
	$root = $root || $(".permissions-widget");
	var ids = [];
	$root.find("input.permission:checked").each(function () {
		ids.push(String($(this).attr("data-permission-id") || $(this).val()));
	});
	return ids;
}

function assertNoPermissionWipe(intendedIds, afterIds, context) {
	var intended = intendedIds
		? (Array.isArray(intendedIds) ? intendedIds : Object.values(intendedIds))
		: [];
	intended = intended.map(String).filter(Boolean);
	if (intended.length > 0 && (!afterIds || afterIds.length === 0)) {
		console.error(
			"[permissions-widget] Permission wipe detected!",
			context || "",
			{ intendedCount: intended.length, afterCount: afterIds ? afterIds.length : 0, intended: intended.slice(0, 20) }
		);
	}
}

/**
 * MODE 1: aggregate leaf permission state → group + #check_all (never touches .permission).
 */
function refresh_permission_widget_group_states() {
	$(".permissions-widget .permission-group").each(function () {
		var $group = $(this);
		var $leaves = $group.parent().find("ul").first().find("input.permission");
		if (!$leaves.length) {
			return;
		}
		var checkedCount = $leaves.filter(":checked").length;
		if (checkedCount === 0) {
			$group.prop({ checked: false, indeterminate: false });
		} else if (checkedCount === $leaves.length) {
			$group.prop({ checked: true, indeterminate: false });
		} else {
			$group.prop({ checked: false, indeterminate: true });
		}
	});

	var $perms = $(".permissions-widget input.permission");
	var total = $perms.length;
	var checked = $perms.filter(":checked").length;
	var $all = $(".permissions-widget #check_all");
	if (total === 0 || !$all.length) {
		return;
	}
	if (checked === 0) {
		$all.prop({ checked: false, indeterminate: false });
	} else if (checked === total) {
		$all.prop({ checked: true, indeterminate: false });
	} else {
		$all.prop({ checked: false, indeterminate: true });
	}
}

/**
 * MODE 2: user toggled a parent (#check_all or .permission-group) → apply to descendants.
 */
function propagateParentCheckboxToChildren($parent) {
	var checked = $parent.prop("checked");
	$parent.prop("indeterminate", false);

	if ($parent.is("#check_all")) {
		$(".permissions-widget input.permission:not(:disabled)").prop({
			checked: checked,
			indeterminate: false
		});
		$(".permissions-widget .permission-group").prop({
			checked: checked,
			indeterminate: false
		});
		return;
	}

	if ($parent.hasClass("permission-group")) {
		$parent.parent().find("ul").first().find("input.permission:not(:disabled)").prop({
			checked: checked,
			indeterminate: false
		});
	}
}

/**
 * MODE 2: user toggled a leaf .permission → re-aggregate parents only.
 */
function propagateChildCheckboxToParents() {
	refresh_permission_widget_group_states();
}

/**
 * User interaction entry point (bound with namespace .permissionsWidget).
 */
function onPermissionsWidgetCheckboxChange(e) {
	if (permissionsWidgetInitializing) {
		return;
	}

	var $target = $(e.target);
	if (!$target.is('input[type="checkbox"]')) {
		return;
	}

	$target.prop("indeterminate", false);

	if ($target.is("#check_all") || $target.hasClass("permission-group")) {
		propagateParentCheckboxToChildren($target);
		refresh_permission_widget_group_states();
		return;
	}

	if ($target.hasClass("permission")) {
		propagateChildCheckboxToParents();
	}
}

function initPermissionsWidgetEvents() {
	$(".permissions-widget")
		.off("change.permissionsWidget", 'input[type="checkbox"]')
		.on("change.permissionsWidget", 'input[type="checkbox"]', onPermissionsWidgetCheckboxChange);
}

/**
 * MODE 1: sync parent indeterminate state from server-rendered / pre-checked DOM.
 */
function bootstrapPermissionsWidgetFromDom() {
	permissionsWidgetInitializing = true;
	refresh_permission_widget_group_states();
	permissionsWidgetInitializing = false;
}

/**
 * Run arbitrary init (e.g. AJAX) without parent→child propagation.
 * @param {function} fn
 */
function runPermissionsWidgetInit(fn) {
	permissionsWidgetInitializing = true;
	try {
		if (typeof fn === "function") {
			fn();
		}
		refresh_permission_widget_group_states();
	} finally {
		permissionsWidgetInitializing = false;
	}
}

/**
 * MODE 1: load permission IDs from backend — tick leaves only, then aggregate parents.
 * @param {number[]|string[]|object} permissions
 */
function update_widget(permissions) {
	var intended = permissions
		? (Array.isArray(permissions) ? permissions : Object.values(permissions))
		: [];

	permissionsWidgetInitializing = true;

	$(".permissions-widget input[type=checkbox]").prop("checked", false);
	$(".permissions-widget input[type=checkbox]").prop("indeterminate", false);
	make_checkboxes_editable();

	for (var i = 0; i < intended.length; i++) {
		var $permission_checkbox = find_permission_checkbox(intended[i]);
		if ($permission_checkbox.length) {
			$permission_checkbox.prop({ checked: true, disabled: false });
		}
	}

	var after = getCheckedPermissionIds();
	assertNoPermissionWipe(intended, after, "update_widget");

	refresh_permission_widget_group_states();
	permissionsWidgetInitializing = false;
}

/**
 * Re-apply leaf checks after policy/SoD styling (MODE 1).
 */
function sync_permission_checkboxes(permissionIds) {
	if (!permissionIds) {
		return;
	}
	var ids = Array.isArray(permissionIds) ? permissionIds : Object.values(permissionIds);

	permissionsWidgetInitializing = true;
	for (var i = 0; i < ids.length; i++) {
		var $cb = find_permission_checkbox(ids[i]);
		if ($cb.length && !$cb.hasClass("permission-policy-invalid")) {
			$cb.prop("checked", true);
		}
	}
	refresh_permission_widget_group_states();
	permissionsWidgetInitializing = false;
}

/**
 * Explicit select-all / clear-all (e.g. Grant Admin) — intentional child update, not via unchecked #check_all.
 */
function permissions_widget_set_all_checked(checked) {
	permissionsWidgetInitializing = true;
	$(".permissions-widget input.permission:not(:disabled)").prop({
		checked: checked,
		indeterminate: false
	});
	$(".permissions-widget .permission-group").prop({
		checked: checked,
		indeterminate: false
	});
	$(".permissions-widget #check_all").prop({
		checked: checked,
		indeterminate: false
	});
	refresh_permission_widget_group_states();
	permissionsWidgetInitializing = false;
}

/**
 * @deprecated Prefer refresh_permission_widget_group_states() for init/AJAX.
 * Legacy full propagation — only safe during user interaction (MODE 2).
 */
function check_indeterminate_checkboxes(_this) {
	if (permissionsWidgetInitializing) {
		refresh_permission_widget_group_states();
		return;
	}

	var $el = $(_this);
	if (!$el.length) {
		return;
	}

	if ($el.is("#check_all") || $el.hasClass("permission-group")) {
		propagateParentCheckboxToChildren($el);
	} else {
		$el.prop("indeterminate", false);
	}

	refresh_permission_widget_group_states();
}

function make_checkboxes_readonly() {
	$(".permissions-widget input[type=checkbox]").prop("readonly", true);
	$(".permissions-widget").on("click.permissionsWidgetReadonly", "input[type=checkbox]", function () {
		return false;
	});
}

function make_checkboxes_editable() {
	$(".permissions-widget input[type=checkbox]").prop("readonly", false);
	$(".permissions-widget").off("click.permissionsWidgetReadonly", "input[type=checkbox]");
}

$(document).ready(function () {
	initPermissionsWidgetEvents();
	bootstrapPermissionsWidgetFromDom();
});
