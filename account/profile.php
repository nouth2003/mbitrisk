<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Render the header and sidebar
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));

$breadcrumb_title_key = "Profile Details";
render_header_and_sidebar(
    ['CUSTOM:permissions-widget.js', 'CUSTOM:profile_mail_config.js'],
    breadcrumb_title_key: $breadcrumb_title_key
);

require_once(realpath(__DIR__ . '/../includes/mail_config_helpers.php'));
$can_edit_mail_config = mail_config_user_can_edit((int) ($_SESSION['uid'] ?? 0));

// Include required functions file
require_once(realpath(__DIR__ . '/../includes/messages.php'));

// If the language was changed
if (isset($_POST['change_language'])) {
    $language = (int)$_POST['languages'];

    // If its not the default selection
    if ($language != 0) {

        // Update the language for the current user
        update_language($_SESSION['uid'], get_name_by_value("languages", $language));

        // Use the new language file
        // Ignoring detections related to language files
        // @phan-suppress-next-line SecurityCheck-PathTraversal
        require_once(language_file());

        // Display an alert
        set_alert(true, "good", $lang['LanguageUpdated']);

    } else {

        // Display an alert
        set_alert(true, "bad", $lang['SelectValidLanguage']);
        // set_alert(true, "bad", "You need to select a valid language");

    }
}

//  If the user wants to enable or disable MFA
if (isset($_POST['mfa_disable']) || isset($_POST['mfa_enable'])) {

    // Redirect to the MFA configuration page
    header("Location: mfa.php");

}

$user_id = $_SESSION['uid'];

// Get the users information
$user_info = get_user_by_id($user_id);
$username = $user_info['username'];
$name = $user_info['name'];
$email = $user_info['email'];
$last_login = format_date($user_info['last_login']);
$teams = get_names_by_multi_values('team', $user_info['teams'], true);
$language = (string)$user_info['lang'];
$multi_factor = (int)$user_info['multi_factor'];
$admin = $user_info['admin'];

$role_id = $user_info['role_id'];

if ($role_id) {
    $role = get_role($role_id);
    if ($role) {
        $role = $role['name'];
    }
} else {
    $role = "-";
}

// Check if a new password was submitted
if (isset($_POST['change_password'])) {

    $team = $_SESSION["user"];
    $current_pass = $_POST['current_pass'];
    $new_pass = $_POST['new_pass'];
    $confirm_pass = $_POST['confirm_pass'];

    // If the user and current password are valid
    if (is_valid_user($team, $current_pass)) {

        // Check the password
        $error_code = valid_password($new_pass, $confirm_pass, $_SESSION['uid']);

        // If the password is valid
        if ($error_code == 1) {

            // Generate the salt
            $salt = generateSalt($team);

            // Generate the password hash
            $hash = generateHash($salt, $new_pass);
            
            // If it is possible to reuse password
            if(check_add_password_reuse_history($_SESSION["uid"], $hash)) {

                // Get user old data
                $old_data = get_salt_and_password_by_user_id($_SESSION['uid']);

                // Add the old data to the pass_history table
                add_last_password_history($_SESSION["uid"], $old_data["salt"], $old_data["password"]);

                // Update the password
                update_password($team, $hash);

                // Clean up other sessions of the user and roll the current session's id
                kill_other_sessions_of_current_user();

                // Expire any active password reset tokens for this user
                expire_reset_token_for_username($username);

                // Display an alert
                set_alert(true, "good", $lang['PasswordUpdated']);

            } else {

                set_alert(true, "bad", $lang['PasswordNoLongerUse']);

            }
        } else {

            // Display an alert
            //set_alert(true, "bad", password_error_message($error_code));

        }
    } else {

        // Display an alert
        set_alert(true, "bad", $lang['PasswordIncorrect']);

    }
}
    
// Check if a reset_custom_display_setting button is clicked
if(isset($_POST['reset_custom_display_settings'])) {

    reset_custom_display_settings();

    // Display an alert
    set_alert(true, "good", $lang['CustomResetSuccessMessage']);
    
}

$mail_field_errors = [];
$mail_form_values = [];
if ($can_edit_mail_config) {
    $mail_settings = mail_config_get_settings();
    $mail_form_values = [
        'transport' => $mail_settings['phpmailer_transport'] ?? 'sendmail',
        'from_email' => $mail_settings['phpmailer_from_email'] ?? '',
        'from_name' => $mail_settings['phpmailer_from_name'] ?? '',
        'replyto_email' => $mail_settings['phpmailer_replyto_email'] ?? '',
        'replyto_name' => $mail_settings['phpmailer_replyto_name'] ?? '',
        'host' => $mail_settings['phpmailer_host'] ?? '',
        'port' => $mail_settings['phpmailer_port'] ?? '587',
        'encryption' => $mail_settings['phpmailer_smtpsecure'] ?? 'none',
        'smtpauth' => ($mail_settings['phpmailer_smtpauth'] ?? 'false') === 'true',
        'smtpautotls' => ($mail_settings['phpmailer_smtpautotls'] ?? 'true') === 'true',
        'username' => $mail_settings['phpmailer_username'] ?? '',
        'prepend' => $mail_settings['phpmailer_prepend'] ?? '',
    ];

    if (isset($_POST['submit_mail_config'])) {
        $save_result = mail_config_save_from_post($_POST);
        if ($save_result['success']) {
            set_alert(true, 'good', $save_result['message']);
            $mail_settings = mail_config_get_settings();
            $mail_form_values = [
                'transport' => $mail_settings['phpmailer_transport'] ?? 'sendmail',
                'from_email' => $mail_settings['phpmailer_from_email'] ?? '',
                'from_name' => $mail_settings['phpmailer_from_name'] ?? '',
                'replyto_email' => $mail_settings['phpmailer_replyto_email'] ?? '',
                'replyto_name' => $mail_settings['phpmailer_replyto_name'] ?? '',
                'host' => $mail_settings['phpmailer_host'] ?? '',
                'port' => $mail_settings['phpmailer_port'] ?? '587',
                'encryption' => $mail_settings['phpmailer_smtpsecure'] ?? 'none',
                'smtpauth' => ($mail_settings['phpmailer_smtpauth'] ?? 'false') === 'true',
                'smtpautotls' => ($mail_settings['phpmailer_smtpautotls'] ?? 'true') === 'true',
                'username' => $mail_settings['phpmailer_username'] ?? '',
                'prepend' => $mail_settings['phpmailer_prepend'] ?? '',
            ];
        } else {
            set_alert(true, 'bad', $save_result['message']);
            $validated = mail_config_validate_input($_POST);
            $mail_field_errors = $validated['errors'];
            $v = $validated['values'];
            $mail_form_values = [
                'transport' => $v['transport'],
                'from_email' => $v['from_email'],
                'from_name' => $v['from_name'],
                'replyto_email' => $v['replyto_email'],
                'replyto_name' => $v['replyto_name'],
                'host' => $v['host'],
                'port' => $v['port'],
                'encryption' => $v['encryption'],
                'smtpauth' => $v['smtpauth'] === 'true',
                'smtpautotls' => $v['smtpautotls'] === 'true',
                'username' => $v['username'],
                'prepend' => $v['prepend'],
            ];
        }
    }
}
?>
<div class="row">
    <div class="col-lg-6 d-flex flex-column my-2">
        <div class="card-body border profile-info-container flex-grow-0 m-b-5">
            <form name="change_language" method="post" action="">
                <div class="form-group">
                    <label><?= $escaper->escapeHtml($lang['FullName']); ?>:</label>
                    <input type="text" class="form-control" disabled value="<?= $escaper->escapeHtml($name); ?>"/>
                </div>
                <div class="form-group">
                    <label><?= $escaper->escapeHtml($lang['EmailAddress']); ?>:</label>
                    <input type="text" class="form-control" disabled value="<?= $escaper->escapeHtml($email); ?>"/>
                </div>
                <div class="form-group">
                    <label><?= $escaper->escapeHtml($lang['Username']); ?>:</label>
                    <input type="text" class="form-control" disabled value="<?= $escaper->escapeHtml($username); ?>"/>
                </div>
                <div class="form-group">
                    <label><?= $escaper->escapeHtml($lang['LastLogin']); ?>:</label>
                    <input type="text" class="form-control" disabled value="<?= $escaper->escapeHtml($last_login); ?>"/>
                </div>
                <div class="form-group">
                    <label><?= $escaper->escapeHtml($lang['Teams']); ?>:</label>
                    <div class="teams-group">
    <?php
        if ($teams) {

            $teams = array_map(function($team) use ($escaper) {
                return $escaper->escapeHtml($team);
            }, $teams);
            $names = array();
            $count = 0;
            $limit = 3;
            $limited = count($teams) > $limit;
                                
            foreach($teams as $team) {
                $names[] = $team;
                $count += 1;
                if ($count == $limit) break;
            }
                                
            if ($limited) {
                echo "
                        <div class='teams-limited'>" . 
                            implode("<br/>", $names) . "<br/>
                            <a class='btn btn-secondary show-more-teams float-end my-1'>Show more...</a>
                        </div>
                ";
            }

            echo "
                        <div class='teams-all'" . ($limited ? "style='display: none;'" : "") . ">" . 
                            implode("<br/>", $teams) . 
                            ($limited ? "<br/><a class='btn btn-secondary show-less-teams float-end my-1'>Show less...</a> " : "" ) . "
                        </div>
            ";

        } else {
            echo "
                        -
            ";
        }
    ?>
                    </div>
                </div>
                <div class="form-group">
                    <label><?= $escaper->escapeHtml($lang['Role']); ?>:</label>
                    <input type="text" class="form-control" disabled value="<?= $escaper->escapeHtml($role); ?>"/>
                </div>
                <div class="form-group">
                    <label><i class="fas fa-info-circle " style="color: #ed3139;" title="<?= $escaper->escapeHtml($lang['AdminRoleDescription']);?>"></i> <?= $escaper->escapeHtml($lang['Admin']); ?>:</label>
                    <input type="text" class="form-control" disabled value="<?= $escaper->escapeHtml(localized_yes_no($admin)); ?>"/>
                </div>
                <div class="form-group">
                    <label>MFA:</label>
                    <div class="w-100 row">
                        <div class="col-9">
                            <input type="text" class="form-control" disabled value="<?= ($multi_factor == 1 ? $escaper->escapeHtml($lang['Enabled']) : $escaper->escapeHtml($lang['Disabled'])); ?>"/>
                        </div>
                        <div class="col-3">
    <?php
        // If MFA is disabled for this user
        if ($multi_factor == 0) {
            // Display the button to enable MFA
            echo "
                            <input name='mfa_enable' type='submit' value='" . $escaper->escapeHtml($lang['EnableMFA']) . "' class='btn btn-submit w-100' />
            ";
        // If MFA is enabled for this user
        } else {
            // If we do not require MFA for all users
            if (!get_setting("mfa_required")) {
                // Display the button to disable MFA
                echo "
                            <input name='mfa_disable' type='submit' value='" . $escaper->escapeHtml($lang['DisableMFA']) . "' class='btn btn-dark w-100' />
                ";
            }
        }
    ?>
                        </div>
                    </div>
                </div>
                <div class="form-group">
                    <label><?= $escaper->escapeHtml($lang['Language']); ?>:</label>
                    <div class="row w-100">
                        <div class="col-9">
                            <?php create_dropdown("languages", get_value_by_name("languages", $language)); ?>
                        </div>
                        <div class="col-3">
                            <input type="submit" name="change_language" value="<?= $escaper->escapeHtml($lang['Update']); ?>"  class="btn btn-submit w-100" />
                        </div>
                    </div>
                </div>
                <div class="form-group">
                    <label><?= $escaper->escapeHtml($lang['Display']); ?>:</label>
                    <input name="reset_custom_display_settings" value="<?= $lang['ResetCustomDisplaySettings']; ?>" class="btn btn-dark" type="submit" >
                </div>
            </form>
    <?php
        // If the API Extra is enabled
        if (api_extra()) {
            // Require the API Extra
            require_once(realpath(__DIR__ . '/../extras/api/index.php'));

            // Display the API Profile
            display_api_profile();
        }
    ?>
        </div>
    <?php

        if (isset($_SESSION['user_type']) && $_SESSION['user_type'] != "ldap") {

            $html = "
        <div class='card-body border flex-grow-1'>
            ";

            $resetRequestMessages = getPasswordReqeustMessages();
            if(count($resetRequestMessages)) {

                $html .= "    
            <div>
                <h4>" . $escaper->escapeHtml($lang['PasswordRequirements']) . "</h4>
                <ul>
                ";

                foreach($resetRequestMessages as $resetRequestMessage) {

                    $html .= "
                    <li>{$resetRequestMessage}</li>
                    ";

                }

                $html .= "
                </ul>
            </div>
                ";

            }

            echo $html;

    ?>
            <div>
                <form class="form-horizontal" action="" method="post">
                    <h4><?= $escaper->escapeHtml($lang['ChangePassword']);?></h4>
                    <div class="form-group">
                        <label><?= $escaper->escapeHtml($lang['CurrentPassword']);?>:</label>
                        <input type="password" class="form-control" id="current_pass" name="current_pass"/>
                    </div> 
                    <div class="form-group">
                        <label><?= $escaper->escapeHtml($lang['NewPassword']);?>:</label>
                        <input type="password" class="form-control" id="new_pass" name="new_pass"/>
                    </div>
                    <div class="form-group">
                        <label><?= $escaper->escapeHtml($lang['ConfirmPassword']);?>:</label>
                        <input type="password" class="form-control" id="confirm_pass" name="confirm_pass"/>
                    </div>
                    <div class="form-group">
                        <button type="submit" class="btn btn-submit" name="change_password" value="submit"><?= $escaper->escapeHtml($lang['Submit']);?></button>
                        <button type="reset" class="btn btn-dark"><?= $escaper->escapeHtml($lang['Reset']);?></button>
                    </div>
                </form>
            </div>
    <?php 
            echo "
        </div>
            ";
        } 
    ?>
    </div>
    <div class="col-lg-6 d-flex flex-column my-2">
        <div class="card-body border">
            <h4><?php echo $escaper->escapeHtml($lang['UserResponsibilities']); ?></h4>
            <div class="permissions-widget">
                <ul>
                    <li>
                        <input class="form-check-input" type="checkbox" id="check_all">
                        <label for="check_all" class="form-check-label mb-0">
                            &nbsp;&nbsp; <?php echo $escaper->escapeHtml($lang['CheckAll']); ?>    
                        </label>
                        <ul>
    <?php

        $permission_groups = get_grouped_permissions($user_id);

        foreach ($permission_groups as $permission_group_name => $permission_group) {

            $permission_group_id = $escaper->escapeHtml("pg-" . $permission_group[0]['permission_group_id']);
            $permission_group_name = $escaper->escapeHtml($permission_group_name);
            $permission_group_description = $escaper->escapeHtml($permission_group[0]['permission_group_description']);

    ?>       
                            <li>
                                <input class="form-check-input permission-group" type="checkbox" id="<?php echo $permission_group_id;?>">
                                <label for="<?php echo $permission_group_id;?>" title="<?php echo $permission_group_description;?>" class="form-check-label mb-0">
                                    &nbsp;&nbsp;<?php echo $permission_group_name;?>
                                </label>
                                <ul>
    <?php

            foreach ($permission_group as $permission) {
                
                $permission_id = $escaper->escapeHtml($permission['permission_id']);
                $permission_key = $escaper->escapeHtml($permission['key']);
                $permission_name = $escaper->escapeHtml($permission['permission_name']);
                $permission_description = $escaper->escapeHtml($permission['permission_description']);
                $selected = $permission['selected'];
    
    ?>
                                        <li>
                                            <input class="form-check-input permission" type="checkbox" name="permissions[]" id="<?php echo $permission_key;?>" value="<?php echo $permission_id;?>" <?php if ($selected) echo "checked='checked'";?>>
                                            <label for="<?php echo $permission_key;?>" title="<?php echo $permission_description;?>" class="form-check-label mb-0">
                                                &nbsp;&nbsp;<?php echo $permission_name;?>
                                            </label>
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
    </div>
</div>
<?php if ($can_edit_mail_config): ?>
<?php
    $mail_transport = $mail_form_values['transport'];
    $mail_from_email = $mail_form_values['from_email'];
    $mail_from_name = $mail_form_values['from_name'];
    $mail_replyto_email = $mail_form_values['replyto_email'];
    $mail_replyto_name = $mail_form_values['replyto_name'];
    $mail_prepend = $mail_form_values['prepend'];
    $mail_host = $mail_form_values['host'];
    $mail_port = $mail_form_values['port'];
    $mail_encryption = $mail_form_values['encryption'];
    $mail_smtpauth = $mail_form_values['smtpauth'];
    $mail_smtpautotls = $mail_form_values['smtpautotls'];
    $mail_username = $mail_form_values['username'];
    $mail_section_title = $lang['MailConfigurationSMTP'] ?? 'Mail Configuration (SMTP)';
?>
<div class="row">
    <div class="col-12 my-2">
        <div class="card-body border">
            <h4><?= $escaper->escapeHtml($mail_section_title); ?></h4>
            <div id="profile-mail-inline-message" class="alert d-none mb-3" role="alert"></div>
            <form id="profile-mail-config-form" name="profile_mail_config" method="post" action="">
                <div class="row">
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-transport"><?= $escaper->escapeHtml($lang['TransportAgent']); ?>:</label>
                            <select name="transport" id="profile-mail-transport" class="form-select<?= !empty($mail_field_errors['transport']) ? ' is-invalid' : ''; ?>">
                                <option value="sendmail"<?= ($mail_transport === 'sendmail') ? ' selected' : ''; ?>>sendmail</option>
                                <option value="smtp"<?= ($mail_transport === 'smtp') ? ' selected' : ''; ?>>smtp</option>
                            </select>
                            <?php if (!empty($mail_field_errors['transport'])): ?>
                            <div class="invalid-feedback d-block"><?= $escaper->escapeHtml($mail_field_errors['transport']); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-prepend"><?= $escaper->escapeHtml($lang['Prepend']); ?>:</label>
                            <input type="text" name="prepend" id="profile-mail-prepend" value="<?= $escaper->escapeHtml($mail_prepend); ?>" class="form-control"/>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-from-name"><?= $escaper->escapeHtml($lang['FromName']); ?>:</label>
                            <input type="text" name="from_name" id="profile-mail-from-name" value="<?= $escaper->escapeHtml($mail_from_name); ?>" class="form-control"/>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-replyto-name"><?= $escaper->escapeHtml($lang['ReplyToName']); ?>:</label>
                            <input type="text" name="replyto_name" id="profile-mail-replyto-name" value="<?= $escaper->escapeHtml($mail_replyto_name); ?>" class="form-control"/>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-from-email"><?= $escaper->escapeHtml($lang['FromEmail']); ?>:</label>
                            <input type="email" name="from_email" id="profile-mail-from-email" value="<?= $escaper->escapeHtml($mail_from_email); ?>" class="form-control<?= !empty($mail_field_errors['from_email']) ? ' is-invalid' : ''; ?>"/>
                            <?php if (!empty($mail_field_errors['from_email'])): ?>
                            <div class="invalid-feedback d-block"><?= $escaper->escapeHtml($mail_field_errors['from_email']); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-replyto-email"><?= $escaper->escapeHtml($lang['ReplyToEmail']); ?>:</label>
                            <input type="email" name="replyto_email" id="profile-mail-replyto-email" value="<?= $escaper->escapeHtml($mail_replyto_email); ?>" class="form-control<?= !empty($mail_field_errors['replyto_email']) ? ' is-invalid' : ''; ?>"/>
                            <?php if (!empty($mail_field_errors['replyto_email'])): ?>
                            <div class="invalid-feedback d-block"><?= $escaper->escapeHtml($mail_field_errors['replyto_email']); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="row profile-mail-smtp"<?= ($mail_transport === 'sendmail') ? " style='display: none;'" : ''; ?>>
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-host"><?= $escaper->escapeHtml($lang['Host']); ?>:</label>
                            <input type="text" name="host" id="profile-mail-host" value="<?= $escaper->escapeHtml($mail_host); ?>" class="form-control<?= !empty($mail_field_errors['host']) ? ' is-invalid' : ''; ?>"/>
                            <?php if (!empty($mail_field_errors['host'])): ?>
                            <div class="invalid-feedback d-block"><?= $escaper->escapeHtml($mail_field_errors['host']); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-port"><?= $escaper->escapeHtml($lang['Port']); ?>:</label>
                            <input type="number" name="port" id="profile-mail-port" value="<?= $escaper->escapeHtml($mail_port); ?>" class="form-control<?= !empty($mail_field_errors['port']) ? ' is-invalid' : ''; ?>"/>
                            <?php if (!empty($mail_field_errors['port'])): ?>
                            <div class="invalid-feedback d-block"><?= $escaper->escapeHtml($mail_field_errors['port']); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="row profile-mail-smtp"<?= ($mail_transport === 'sendmail') ? " style='display: none;'" : ''; ?>>
                    <div class="col-lg-6">
                        <div class="form-check form-group">
                            <input type="checkbox" name="smtpautotls" id="profile-mail-smtpautotls" class="form-check-input"<?= $mail_smtpautotls ? " checked='checked'" : ''; ?>/>
                            <label class="form-check-label mb-0" for="profile-mail-smtpautotls"><?= $escaper->escapeHtml($lang['EnableTLSEncryptionAutomaticallyIfAServerSupportsIt']); ?></label>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-check form-group">
                            <input type="checkbox" name="smtpauth" id="profile-mail-smtpauth" class="form-check-input"<?= $mail_smtpauth ? " checked='checked'" : ''; ?>/>
                            <label class="form-check-label mb-0" for="profile-mail-smtpauth"><?= $escaper->escapeHtml($lang['SMTPAuthentication']); ?></label>
                        </div>
                    </div>
                </div>
                <div class="row profile-mail-smtpauth"<?= ($mail_transport === 'sendmail' || !$mail_smtpauth) ? " style='display: none;'" : ''; ?>>
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-username"><?= $escaper->escapeHtml($lang['Username']); ?>:</label>
                            <input type="text" name="username" id="profile-mail-username" value="<?= $escaper->escapeHtml($mail_username); ?>" class="form-control"/>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-password"><?= $escaper->escapeHtml($lang['Password']); ?>:</label>
                            <input type="password" name="password" id="profile-mail-password" value="" placeholder="<?= $escaper->escapeHtml($lang['ChangeCurrentValue'] ?? 'Leave blank to keep current value'); ?>" class="form-control" autocomplete="new-password"/>
                        </div>
                    </div>
                </div>
                <div class="row profile-mail-smtpauth"<?= ($mail_transport === 'sendmail' || !$mail_smtpauth) ? " style='display: none;'" : ''; ?>>
                    <div class="col-lg-6">
                        <div class="form-group">
                            <label for="profile-mail-encryption"><?= $escaper->escapeHtml($lang['Encryption']); ?>:</label>
                            <select name="encryption" id="profile-mail-encryption" class="form-select<?= !empty($mail_field_errors['encryption']) ? ' is-invalid' : ''; ?>">
                                <option value="none"<?= ($mail_encryption === 'none') ? ' selected' : ''; ?>>None</option>
                                <option value="tls"<?= ($mail_encryption === 'tls') ? ' selected' : ''; ?>>TLS</option>
                                <option value="ssl"<?= ($mail_encryption === 'ssl') ? ' selected' : ''; ?>>SSL</option>
                            </select>
                            <?php if (!empty($mail_field_errors['encryption'])): ?>
                            <div class="invalid-feedback d-block"><?= $escaper->escapeHtml($mail_field_errors['encryption']); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="row mt-2">
                    <div class="col-lg-6">
                        <input type="submit" name="submit_mail_config" value="<?= $escaper->escapeHtml($lang['Update']); ?>" class="btn btn-submit"/>
                    </div>
                </div>
            </form>
            <hr class="my-4"/>
            <div>
                <strong><?= $escaper->escapeHtml($lang['TestMailSettings']); ?></strong>
                <p class="text-muted small mb-2"><?= $escaper->escapeHtml($lang['ProfileTestMailDescription'] ?? 'Send a test email to your profile email address using the saved SMTP settings.'); ?></p>
                <button type="button" id="profile-mail-test-btn" class="btn btn-submit"><?= $escaper->escapeHtml($lang['Send']); ?></button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>
<script type="text/javascript">
    $(document).ready(function() {

        // Configure the 'Back' button
        setTimeout(() => {
            $("div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.submenu a").text("Back");
        }, 0);
        $("div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.submenu a").attr("href", "javascript:history.go(-1)");

        $('.show-more-teams, .show-less-teams').click(function() {
            $('.teams-limited').toggle();
            $('.teams-all').toggle();
        });

        // Make User responsibilities checkboxes readonly
        make_checkboxes_readonly();

    });
</script>
<style>

    /* Only show the 'Back' button */
    div.page-breadcrumb ol.breadcrumb li.breadcrumb-item:not(.submenu) {
        display: none;
    }
    
    div.page-breadcrumb ol.breadcrumb li.breadcrumb-item.submenu::before {
        display: none;
    }

    .scroll {
        max-height:650px;
        overflow-y: scroll;
    }

    input[type=checkbox][readonly] + label {
        color: inherit;
    }

    .admin-info:before {
        font-family: "Font Awesome 6 Free";
        font-weight: "900";
        content: "\f05A";
        display: inline-block;
        padding-right: 3px;
        color: red;
    }

    input[type=checkbox][readonly] + label {
        color: inherit;
    }

</style>
<?php
	// Render the footer of the page. Please don't put code after this part.
	render_footer();
?>