<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */


    require_once(realpath(__DIR__ . '/require_admin.php'));
    require_once(realpath(__DIR__ . '/../includes/mail.php'));
    // Loads rbac_permission_policy + rbac_permission_sod (do not require those again — avoids redeclare fatal)
    require_once(realpath(__DIR__ . '/../includes/rbac_unified_store.php'));

    $admin = 0;
    $default = 0;

    // Process POST before any HTML output (avoids 500 / headers-already-sent on validation errors)
    if (isset($_POST['save_role_responsibilities'])) {
        $role_id = (int) $_POST['role'];
        $responsibilities = isset($_POST['permissions']) ? array_filter($_POST['permissions'], 'ctype_digit') : [];
        $admin = isset($_POST['admin']) ? 1 : 0;
        $default = isset($_POST['default']) ? 1 : 0;

        if ($role_id) {
            $requested_permission_ids = array_map('intval', $responsibilities);
            if (save_role_responsibilities($role_id, $admin, $default, $responsibilities)) {
                set_alert(true, 'good', $lang['SavedSuccess']);
                $_GET['role'] = (string) $role_id;
                if (!$admin && $requested_permission_ids !== []) {
                    $saved_permission_ids = array_map('intval', get_responsibilites_by_role_id($role_id));
                    $not_saved = array_diff($requested_permission_ids, $saved_permission_ids);
                    if ($not_saved !== []) {
                        $not_saved_names = get_names_by_multi_values('permissions', array_values($not_saved), false, ', ', true);
                        set_alert(
                            true,
                            'bad',
                            'Some permissions were not saved (not allowed for this role): ' . $not_saved_names
                        );
                    }
                }
            }
        } else {
            set_alert(true, 'bad', 'Role is required.');
        }
    } elseif (isset($_POST['add_role'])) {
        $role_name = !empty($_POST['role_name']) ? trim($_POST['role_name']) : '';
        if (empty($role_name)) {
            set_alert(true, 'bad', $escaper->escapeHtml($lang['TheRoleNameCannotBeEmpty']));
            refresh();
        }

        $new_id = add_role($role_name);
        if ($new_id > 0) {
            $_GET['role'] = (string) $new_id;
        }
        refresh();
    } elseif (isset($_POST['delete_role'])) {
        $role_id = (int) ($_POST['role'] ?? 0);
        if (!$role_id || $role_id === 1) {
            set_alert(true, 'bad', $escaper->escapeHtml($lang['CantDeleteAdministratorRole']));
        } else {
            try {
                delete_role($role_id);
                set_alert(true, 'good', $escaper->escapeHtml($lang['DeletedSuccess']));
            } catch (Throwable $e) {
                error_log('delete_role failed role_id=' . $role_id . ': ' . $e->getMessage());
                set_alert(true, 'bad', 'Could not delete role. ' . $e->getMessage());
            }
            refresh();
        }
    }

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    render_header_and_sidebar(['CUSTOM:permissions-widget.js', 'CUSTOM:common.js'], ['check_admin' => true]);

    $edit_role_id = isset($_GET['role']) ? (int) $_GET['role'] : (isset($_POST['role']) ? (int) $_POST['role'] : 0);
    if ($edit_role_id > 0) {
        $role_for_form = get_role($edit_role_id);
        if ($role_for_form) {
            $admin = !empty($role_for_form['admin']) ? 1 : 0;
            $default = !empty($role_for_form['default']) ? 1 : 0;
        }
    }
    $permission_policy_status = $edit_role_id > 0
        ? rbac_permission_policy_status_for_legacy_role($edit_role_id)
        : ['invalid' => [], 'allowed_categories' => [], 'role_slug' => ''];
    $permission_sod_status = $edit_role_id > 0
        ? rbac_permission_sod_status_for_legacy_role($edit_role_id)
        : ['by_permission' => [], 'conflicts' => []];
    $role_template_permission_ids = $edit_role_id > 0
        ? array_flip(array_map('intval', get_responsibilites_by_role_id($edit_role_id)))
        : [];

    $role_permissions_by_value = [];
    $db_roles = db_open();
    $stmt_roles = $db_roles->query('SELECT `value` FROM `user_business_roles` ORDER BY `value`');
    while ($row = $stmt_roles->fetch(PDO::FETCH_ASSOC)) {
        $brv = (int) $row['value'];
        if ($brv > 0) {
            $role_permissions_by_value[$brv] = array_values(array_map(
                'intval',
                get_responsibilites_by_role_id($brv)
            ));
        }
    }
    db_close($db_roles);
?>
<div class="row bg-white">
    <div class="col-12 ">
        <div class="card-body my-2 border">
            <form id="add_role_form" method="post" action="">
                <input type="hidden" name="add_role" value="true">
                <h4><?= $escaper->escapeHtml($lang['AddNewRole']); ?></h4>
                <div class="row">
                    <div class="col-md-4">
                        <input name="role_name" value="" class="form-field form-control" type="text" placeholder="<?= $escaper->escapeHtml($lang['RoleName']); ?>"  class="form-control" required title="<?= $escaper->escapeHtml($lang['RoleName']); ?>"/>                        
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-submit"><?= $escaper->escapeHtml($lang['Add']) ?></button>
                    </div>
                </div>
            </form>
        </div>
        <div class="card-body my-2 border">
            <form id="update_delete_role_form" method="post" action="">
                <h4><?= $escaper->escapeHtml($lang['EditRole']); ?></h4>
                <div class="row">
                    <div class="col-md-4">
    <?php
                        create_dropdown("user_business_roles", $edit_role_id > 0 ? (string) $edit_role_id : "", "role", true, false, false, "required");

    ?>
                    </div>  
                     <div class="col-md-2">
                        <button class="btn btn-primary" name="delete_role" value="true" type="submit"><?= $escaper->escapeHtml($lang['Delete']); ?></button>
                     </div>
                </div>
                <div class="row mt-3">
                    <div class="col-12 form-group">
                        <div class="form-check">
                            <input  type="checkbox" name="default" id="default" <?php if ($default) echo "checked='checked'";?> class="form-check-input">
                            <label class="form-check-label mb-0 ms-2" for="default"><?= $escaper->escapeHtml($lang['DefaultUserRole']);?></label>
                        </div>
                    </div>
                    <div class="col-12 form-group admin-button">
                        <button id="admin_button" type="button" class="btn btn-submit" data-grant="<?= $escaper->escapeHtml($lang['GrantAdmin']); ?>" data-remove="<?= $escaper->escapeHtml($lang['RemoveAdmin']); ?>" title="<?= $escaper->escapeHtml($lang['AdminRoleDescription']);?>"><?= $escaper->escapeHtml($lang['GrantAdmin']);?></button>
                        <input type="checkbox" name="admin" id="admin"<?= $admin ? ' checked' : ''; ?>>
                        <div class="mt-2 col-4 form-group alert alert-danger admin-alert" role="alert">
                            <?= $escaper->escapeHtml($lang['UserResponsibilitiesCannotBeEditedWhenUserIsAnAdmin']); ?>
                        </div>
                    </div>
                    <div class="col-12 form-group">
                        <h4><?= $escaper->escapeHtml($lang['UserResponsibilities']); ?></h4>
                        <style>
                            .permissions-widget .permission:not(.permission-policy-invalid):not(.permission-sod-conflict) + label {
                                color: inherit;
                            }
                            .permission-policy-invalid + label { color: #b02a37 !important; opacity: 0.85; }
                            .permission-policy-invalid { cursor: not-allowed; }
                            .permission-sod-conflict + label { color: #b45309 !important; }
                            .permission-sod-conflict { outline: 1px dashed #b45309; }
                            .rbac-perm-legend { font-size: 0.9rem; margin-bottom: 0.75rem; }
                            .rbac-perm-legend span { margin-right: 1.25rem; }
                            .rbac-perm-legend .dot-ok { color: inherit; }
                            .rbac-perm-legend .dot-policy { color: #b02a37; }
                            .rbac-perm-legend .dot-sod { color: #b45309; }
                        </style>
                        <div class="rbac-perm-legend alert alert-light border py-2" role="note">
                            <span class="dot-ok"><strong>■</strong> <?= $escaper->escapeHtml($lang['AllowedForThisRole'] ?? 'Allowed for this role — can assign'); ?></span>
                            <span class="dot-policy"><strong>■</strong> <?= $escaper->escapeHtml($lang['NotAllowedForThisRole'] ?? 'Not allowed for this role — cannot assign'); ?></span>
                            <span class="dot-sod"><strong>■</strong> <?= $escaper->escapeHtml($lang['SodConflict'] ?? 'SoD conflict — cannot combine'); ?></span>
                        </div>
                        <div id="rbac_policy_hint" class="alert alert-info py-2 d-none" role="note"></div>
                        <div class="permissions-widget">
                            <ul>
                                <li>
                                    <input class="form-check-input" type="checkbox" id="check_all">
                                    <label for="check_all" class="form-check-label mb-0 ms-2"><?= $escaper->escapeHtml($lang['CheckAll']); ?></label>
                                    <ul>
    <?php
        $permission_groups = get_grouped_permissions();

        foreach ($permission_groups as $permission_group_name => $permission_group) {
            $permission_group_id = $escaper->escapeHtml("pg-" . $permission_group[0]['permission_group_id']);
            $permission_group_name = $escaper->escapeHtml($permission_group_name);
            $permission_group_description = $escaper->escapeHtml($permission_group[0]['permission_group_description']);
    ?>       
                                        <li>
                                            <input class="form-check-input permission-group" type="checkbox" id="<?= $permission_group_id;?>">
                                            <label for="<?= $permission_group_id;?>" title="<?= $permission_group_description;?>" class="form-check-label mb-0 ms-2"><?= $permission_group_name;?></label>
                                            <ul>
    <?php
            foreach ($permission_group as $permission) {
                $permission_id = (int) $permission['permission_id'];
                $permission_id_esc = $escaper->escapeHtml((string) $permission_id);
                $permission_key = $escaper->escapeHtml($permission['key']);
                $permission_name = $escaper->escapeHtml($permission['permission_name']);
                $permission_description = $escaper->escapeHtml($permission['permission_description']);
                $in_template = isset($role_template_permission_ids[$permission_id]);
                $policy_invalid = !$in_template ? ($permission_policy_status['invalid'][$permission_id] ?? null) : null;
                $sod_conflict = $permission_sod_status['by_permission'][$permission_id][0] ?? null;
                $invalid_class = '';
                if ($policy_invalid) {
                    $invalid_class = ' permission-policy-invalid';
                } elseif ($sod_conflict) {
                    $invalid_class = ' permission-sod-conflict';
                }
                $policy_title = $policy_invalid
                    ? $escaper->escapeHtml($policy_invalid['reason'])
                    : ($sod_conflict
                        ? $escaper->escapeHtml($sod_conflict['reason'])
                        : $permission_description);
                $policy_disabled = $policy_invalid ? ' disabled' : '';
                $is_checked = $in_template ? ' checked' : '';
    ?>       
                                                <li>
                                                    <input class="form-check-input permission<?= $invalid_class; ?>" type="checkbox" name="permissions[]" id="<?= $permission_key;?>" value="<?= $permission_id_esc;?>" data-permission-id="<?= $permission_id_esc;?>"<?= $policy_disabled . $is_checked; ?>>
                                                    <label for="<?= $permission_key;?>" title="<?= $policy_title; ?>" class="form-check-label mb-0 ms-2"><?= $permission_name;?></label>
                                                </li>
    <?php
            }
    ?>  
                                            </ul>
                                        </li>
    <?php
        }
    ?>
                                    </ul>
                                </li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-12">
                        <button class="btn btn-submit" name="save_role_responsibilities" type="submit"><?= $escaper->escapeHtml($lang['Update']); ?></button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
    var ROLE_PERMISSIONS_BY_VALUE = <?= json_encode($role_permissions_by_value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var INITIAL_EDIT_ROLE_ID = <?= (int) $edit_role_id; ?>;
    var INITIAL_PERMISSION_POLICY = <?= json_encode($permission_policy_status, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var INITIAL_PERMISSION_SOD = <?= json_encode($permission_sod_status, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    function responsibilitiesApiUrl() {
        if (typeof BASE_URL !== "undefined" && BASE_URL) {
            return BASE_URL + "/api/role_responsibilities/get_responsibilities";
        }
        return "../api/role_responsibilities/get_responsibilities";
    }

    function rolePermissionIds(roleId, responsibilities) {
        if (responsibilities && responsibilities.length) {
            return responsibilities;
        }
        if (ROLE_PERMISSIONS_BY_VALUE && ROLE_PERMISSIONS_BY_VALUE[roleId]) {
            return ROLE_PERMISSIONS_BY_VALUE[roleId];
        }
        return [];
    }

    function applyRolePermissionTemplate(roleId, responsibilities, options) {
        options = options || {};
        var ids = rolePermissionIds(roleId, responsibilities);
        if (options.fullReset) {
            update_widget(ids);
        } else {
            sync_permission_checkboxes(ids);
        }
        refresh_permission_widget_group_states();
    }

    function applyInitialRolePermissionState(roleId) {
        var ids = rolePermissionIds(roleId, null);
        runPermissionsWidgetInit(function() {
            sync_permission_checkboxes(ids);
            applyPermissionPolicy(INITIAL_PERMISSION_POLICY, ids);
            applyPermissionSod(INITIAL_PERMISSION_SOD);
        });
        if ($("#admin").is(":checked")) {
            make_checkboxes_readonly();
        }
        update_admin_button();
    }

    $(document).ready(function(){

        if ($("#role").val()) {
            var roleId = $("#role").val();
            // After save/reload: trust server-rendered checkboxes + ROLE_PERMISSIONS_BY_VALUE (do not wipe via API).
            if (INITIAL_EDIT_ROLE_ID > 0 && String(roleId) === String(INITIAL_EDIT_ROLE_ID)) {
                applyInitialRolePermissionState(roleId);
            } else {
                applyRolePermissionTemplate(roleId, null, { fullReset: true });
                get_responsibilities(roleId);
            }
        }

        if ($("#admin").is(":checked")) {
            refresh_permission_widget_group_states();
            make_checkboxes_readonly();
        }

        $("#role").change(function(){
            // If role is unselected, uncheck all responsibilities
            if(!$(this).val()) {
                $("#admin").prop("checked", false);
                $("#default").prop("checked", false);
                $("#admin").prop("readonly", false);

                $(".permissions-widget input[type=checkbox]").prop("checked", false);
                $(".permissions-widget input[type=checkbox]").prop("indeterminate", false);
                make_checkboxes_editable();

                update_admin_button();
            } else {
                $("#admin").prop("checked", false);
                applyRolePermissionTemplate($(this).val(), null, { fullReset: true });
                get_responsibilities($(this).val());
            }
        });

        $("#add_role_form").submit(function() {

            // Prevent the form from submitting
            event.preventDefault();

            // Check if the role name is not empty
            if (!checkAndSetValidation(this)) {
                return;
            }

            // Submit the form using native javascript submit method
            $(this)[0].submit();

        });

        $("#update_delete_role_form").submit(function() {

            // Prevent the form from submitting
            event.preventDefault();

            // Find the submit button that was clicked
            const clickedButton = $(document.activeElement);
            const buttonName = clickedButton.attr('name');
            const buttonValue = clickedButton.val();

            // Append the clicked button's name and value to the form data
            $('<input>').attr({ type: 'hidden', name: buttonName, value: buttonValue }).appendTo('#update_delete_role_form');

            // Check if the delete button was clicked
            if (buttonName === 'delete_role') {
                
                // Check if a role is selected
                if (!$("#role").val()) {
                    showAlertFromMessage("<?= $escaper->escapeHtml($lang['PleaseSelectARoleBeforeDeleting']); ?>");
                    return;
                }

                // Confirm the deletion
                confirm("<?= $escaper->escapeHtml($lang['AreYouSureYouWantToDeleteThisRole']); ?>", function() {

                        // Submit the form
                        $("#update_delete_role_form")[0].submit();

                    }
                );

            } else {

                // Submit the form
                $("#update_delete_role_form")[0].submit();
                
            }

        });

        $("#admin_button").click(function(){
            $("#admin").prop("checked", !$("#admin").prop("checked"));
            if ($("#admin").prop("checked")) {
                permissions_widget_set_all_checked(true);
                make_checkboxes_readonly();
            } else {
                make_checkboxes_editable();
            }
            update_admin_button();
        });

        update_admin_button();
    });

    function update_admin_button() {
        admin = $("#admin").prop("checked");
        admin_button = $("#admin_button");
        remove_text = admin_button.data("remove");
        grant_text = admin_button.data("grant");

        $("#admin_button").text(admin ? remove_text : grant_text);

        // Toggle the button color
        if (admin) {
            $("#admin_button").removeClass("btn-submit");
            $("#admin_button").addClass("btn-primary");
        } else {
            $("#admin_button").removeClass("btn-primary");
            $("#admin_button").addClass("btn-submit");
        }

        $("#admin_button").prop("disabled", $("#admin").prop("readonly"));
    }

    function applyPermissionSod(sod) {
        $(".permissions-widget input.permission").each(function() {
            if (!$(this).hasClass("permission-policy-invalid")) {
                $(this).removeClass("permission-sod-conflict");
            }
        });
        if (!sod || !sod.by_permission) {
            return;
        }
        for (var pid in sod.by_permission) {
            if (!sod.by_permission.hasOwnProperty(pid)) {
                continue;
            }
            var entries = sod.by_permission[pid];
            if (!entries || !entries.length) {
                continue;
            }
            var reason = entries[0].reason || "Conflict with another permission";
            var $cb = find_permission_checkbox(pid);
            if ($cb.hasClass("permission-policy-invalid") || $cb.prop("disabled")) {
                continue;
            }
            $cb.addClass("permission-sod-conflict");
            var $label = $cb.next("label");
            if (!$label.data("orig-title")) {
                $label.data("orig-title", $label.attr("title") || "");
            }
            $label.attr("title", reason);
        }
    }

    function refreshPermissionSodFromSelection() {
        var roleId = $("#role").val();
        if (!roleId) {
            return;
        }
        var selected = [];
        $(".permissions-widget input.permission:checked").each(function() {
            selected.push($(this).val());
        });
        $.get(BASE_URL + "/api/role_responsibilities/permission_sod", {
            role_id: roleId,
            permission_ids: selected.join(",")
        }, function(data) {
            if (data && data.data) {
                applyPermissionSod(data.data);
            }
        });
    }

    $(document).on("change", ".permissions-widget input.permission", function() {
        refreshPermissionSodFromSelection();
    });

    function updatePolicyHint(policy) {
        var $hint = $("#rbac_policy_hint");
        if (!$hint.length || !policy) {
            $hint.addClass("d-none");
            return;
        }
        var allowed = policy.allowed_categories || [];
        var slug = policy.role_slug || "";
        if (allowed.indexOf("ALL") >= 0 || allowed.length === 0) {
            $hint.addClass("d-none");
            return;
        }
        var msg = "Role «" + slug + "»: allowed permission groups — " + allowed.join(", ")
            + ". Red items are blocked by policy (e.g. SYSTEM/ADMIN need GLOBAL_ADMIN).";
        $hint.text(msg).removeClass("d-none");
    }

    function applyPermissionPolicy(policy, templatePermissionIds) {
        updatePolicyHint(policy);
        var keepTemplate = {};
        if (templatePermissionIds) {
            var tids = Array.isArray(templatePermissionIds) ? templatePermissionIds : Object.values(templatePermissionIds);
            for (var t = 0; t < tids.length; t++) {
                keepTemplate[String(tids[t])] = true;
            }
        }
        $(".permissions-widget input.permission").each(function() {
            var id = String($(this).attr("data-permission-id") || $(this).val());
            $(this).removeClass("permission-policy-invalid permission-sod-conflict");
            if (keepTemplate[id]) {
                $(this).prop("disabled", false);
                return;
            }
            $(this).prop("disabled", false);
            $(this).next("label").attr("title", $(this).next("label").data("orig-title") || "");
        });
        if (!policy || !policy.invalid || Object.keys(policy.invalid).length === 0) {
            if (templatePermissionIds) {
                sync_permission_checkboxes(templatePermissionIds);
            }
            refresh_permission_widget_group_states();
            return;
        }
        for (var pid in policy.invalid) {
            if (!policy.invalid.hasOwnProperty(pid) || keepTemplate[String(pid)]) {
                continue;
            }
            var info = policy.invalid[pid];
            var $cb = find_permission_checkbox(pid);
            $cb.addClass("permission-policy-invalid").removeClass("permission-sod-conflict");
            $cb.prop("disabled", true).prop("checked", false);
            var reason = info.reason || "Not allowed for this role";
            var $label = $cb.next("label");
            if (!$label.data("orig-title")) {
                $label.data("orig-title", $label.attr("title") || "");
            }
            $label.attr("title", reason);
        }
        if (templatePermissionIds) {
            sync_permission_checkboxes(templatePermissionIds);
        }
        refresh_permission_widget_group_states();
    }

    function get_responsibilities(role_id) {
        if (!role_id) {
            return;
        }
        $.ajax({
            type: "GET",
            dataType: "json",
            url: responsibilitiesApiUrl(),
            data: {
                role_id: role_id
            },
            success: function(data) {
                if (!data || !data.data || (data.status != 200 && data.status !== 200)) {
                    applyRolePermissionTemplate(role_id, null, { fullReset: false });
                    return;
                }

                var responsibilities = data.data.responsibilities || [];
                ROLE_PERMISSIONS_BY_VALUE[role_id] = responsibilities;

                $("#admin").prop("checked", isFlagOn(data.data.admin));
                $("#default").prop("checked", isFlagOn(data.data.default));
                $("#admin").prop("readonly", data.data.value == "1");

                runPermissionsWidgetInit(function() {
                    applyRolePermissionTemplate(role_id, responsibilities, { fullReset: true });
                    applyPermissionPolicy(data.data.permission_policy, responsibilities);
                    applyPermissionSod(data.data.permission_sod);
                    sync_permission_checkboxes(responsibilities);
                });

                if (isFlagOn(data.data.admin)) {
                    permissions_widget_set_all_checked(true);
                    make_checkboxes_readonly();
                } else {
                    make_checkboxes_editable();
                }
                update_admin_button();
            },
            error: function(xhr,status,error) {
                applyRolePermissionTemplate(role_id, null, { fullReset: false });
                if(xhr.responseJSON && xhr.responseJSON.status_message) {
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }
        });
    }
</script>
<?php
    // Render the footer of the page. Please don't put code after this part.
    render_footer();
?>