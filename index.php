<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Start output buffering to prevent header issues
ob_start();

// Enable error reporting for debugging
ini_set('display_errors', 1);
error_reporting(E_ALL);

// Set custom error handler to catch all errors
set_error_handler(function($severity, $message, $file, $line) {
    error_log("PHP ERROR [$severity]: $message in $file:$line");
    echo "<!-- ERROR: $message in $file:$line -->";
    return false; // Don't suppress errors for now
});

// Set exception handler
set_exception_handler(function($e) {
    error_log("UNCAUGHT EXCEPTION: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    echo "<!-- EXCEPTION: " . $e->getMessage() . " -->";
    http_response_code(500);
    echo "System error occurred";
    exit;
});

// Define security constant at the very beginning
define('IN_SIMPLERISK', true);

// Add shutdown function to trace execution
register_shutdown_function(function() {
    $error = error_get_last();
    if ($error) {
        echo "<pre>FATAL ERROR:";
        print_r($error);
        echo "</pre>";
    } else {
        echo "<!-- SHUTDOWN: NO FATAL ERROR -->";
    }
});

// Include the SimpleRisk configuration file
error_log("LOGIN_DEBUG: Starting index.php - including config.php");
require_once realpath(__DIR__ . "/includes/config.php");
error_log("LOGIN_DEBUG: Config.php included successfully");

// If the database hasn't been installed yet
if (defined("SIMPLERISK_INSTALLED") && SIMPLERISK_INSTALLED == "false") {
    // Include the required installation file
    require_once realpath(__DIR__ . "/includes/install.php");

    // Call the SimpleRisk installation process
    simplerisk_installation();
}
// The SimpleRisk database has been installed
else {
    error_log("LOGIN_DEBUG: Database installed, starting main flow");
    try {
    error_log("LOGIN_DEBUG: Define security constant BEFORE requiring files");
    //error_log("LOGIN_DEBUG: Security constant already defined");

    error_log("LOGIN_DEBUG: Including required files");
    // Include required functions file
    require_once realpath(__DIR__ . "/includes/functions.php");
    require_once realpath(__DIR__ . "/includes/authenticate.php");
    require_once realpath(__DIR__ . "/includes/display.php");
    require_once realpath(__DIR__ . "/includes/alerts.php");
    require_once realpath(__DIR__ . "/includes/extras.php");
    require_once realpath(__DIR__ . "/includes/install.php");
    require_once realpath(__DIR__ . "/vendor/autoload.php");
    error_log("LOGIN_DEBUG: All required files included successfully");

    // Include Laminas Escaper for HTML Output Encoding
    $escaper = new Laminas\Escaper\Escaper("utf-8");
    // Add various security headers
    add_security_headers();

    // Initialize session BEFORE any login processing to ensure alerts can be stored
    if (!isset($_SESSION)) {
        // Session handler is database
        if (USE_DATABASE_FOR_SESSIONS == "true") {
            session_set_save_handler('sess_open', 'sess_close', 'sess_read', 'sess_write', 'sess_destroy', 'sess_gc');
        }

        // Start session
        $parameters = [
            "lifetime" => 0,
            "path" => "/",
            "domain" => "",
            "secure" => function_exists('request_is_https') ? request_is_https() : !empty($_SERVER['HTTPS']),
            "httponly" => true,
            "samesite" => "Strict",
        ];
        session_set_cookie_params($parameters);

        sess_gc(1440);
        session_name('SimpleRisk');
        session_start();

        // Generate CSRF token if not exists
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        // Generate CSP nonce for this request
        $GLOBALS['csp_nonce'] = base64_encode(random_bytes(16));
    }

    // Get the number of users in the database
    $db = db_open();
    
    // Validate DB connection
    if (!$db) {
        error_log("DB CONNECTION FAILED");
        http_response_code(500);
        echo "Database connection failed. Please contact administrator.";
        exit;
    }
    
    $stmt = $db->prepare("SELECT count(value) as count FROM `user`;");
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $count = $result["count"];
    db_close($db);

    // Include the language file
    // Ignoring detections related to language files
    // @phan-suppress-next-line SecurityCheck-PathTraversal
    require_once(language_file());

    // If the database has been installed but there are no users
    if ($count == 0) {
        // Create the default admin account
        create_default_admin_account();

        // Don't display the rest of the page
        exit();
    }
    // Otherwise go about the standard login process
    else {
        // Checking for the SAML logout status
        if (custom_authentication_extra() && isset($_REQUEST["LogoutState"])) {
            global $lang;
            // Parse the logout state
            $state = \SimpleSAML\Auth\State::loadState((string) $_REQUEST["LogoutState"], "MyLogoutState");
            $ls = $state["saml:sp:LogoutStatus"]; /* Only works for SAML SP */
            if ($ls["Code"] === "urn:oasis:names:tc:SAML:2.0:status:Success" && !isset($ls["SubCode"])) {
                /* Successful logout. */
                set_alert(true, "good", $lang["SAMLLogoutSuccessful"]);
            } else {
                /* Logout failed. Tell the user to close the browser. */
                set_alert(true, "bad", $lang["SAMLLogoutFailed"]);
            }
        }
        // If the login form was posted
        $user='';
        error_log("LOGIN_DEBUG: STEP 1: Checking POST request - POST data: " . print_r($_POST, true));
        error_log("LOGIN_DEBUG: STEP 1: Submit button present: " . (isset($_POST["submit"]) ? "YES" : "NO"));
        if (isset($_POST["submit"])) {
            echo "STEP 2: Login submitted<br>";
            // Start timing measurement for login process
            $login_start = microtime(true);
            error_log("LOGIN_DEBUG: STEP 2: Login process started at " . date('Y-m-d H:i:s') . " for user: " . (!empty($_POST["user"]) ? trim($_POST["user"]) : '[empty]'));
            error_log("LOGIN_DEBUG: STEP 2: POST data received - user: " . (!empty($_POST["user"]) ? trim($_POST["user"]) : '[empty]') . ", pass length: " . (!empty($_POST["pass"]) ? strlen($_POST["pass"]) : 0));
            $user = !empty($_POST["user"]) ? trim($_POST["user"]) : '';
            $pass = !empty($_POST["pass"]) ? $_POST["pass"] : '';
            error_log("LOGIN_DEBUG: Processed variables - user: '$user', pass length: " . strlen($pass));

            // check if the username is empty
            if (empty($user)) {
                error_log("LOGIN_DEBUG: STEP 3: Empty username detected");

                // Display an alert
                set_alert(true, "bad", $escaper->escapeHtml($lang["UsernameCannotBeEmpty"]));
                error_log("LOGIN_DEBUG: STEP 4: Alert set for empty username");

                // Always redirect to refresh the page and show the alert
                // This matches the behavior of invalid credentials flow
                error_log("LOGIN_DEBUG: STEP 5: About to redirect for empty username");
                header("Location: index.php");
                error_log("LOGIN_DEBUG: STEP 6: Redirect header sent, now calling exit()");
                exit();

            }

            // check if the password is empty
            if (empty(trim($pass))) {
                error_log("LOGIN_DEBUG: STEP 3: Empty password detected");

                // Display an alert
                set_alert(true, "bad", $escaper->escapeHtml($lang["PasswordCannotBeEmptyOrContainOnlySpaces"]));
                error_log("LOGIN_DEBUG: STEP 4: Alert set for empty password");

                // Always redirect to refresh the page and show the alert
                // This matches the behavior of invalid credentials flow
                error_log("LOGIN_DEBUG: STEP 5: About to redirect for empty password");
                header("Location: index.php");
                error_log("LOGIN_DEBUG: STEP 6: Redirect header sent, now calling exit()");
                exit();
                
            }

            // Check for expired lockouts
            check_expired_lockouts();

            // Validate CSRF token
            if (!isset($_POST['csrf_token']) || !isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
                http_response_code(403);
                exit("Invalid request - CSRF token validation failed");
            }

            // If the user is valid
            $t1 = microtime(true);
            error_log("LOGIN_DEBUG: Starting is_valid_user() at " . number_format(($t1 - $login_start), 4) . "s");
            if (is_valid_user($user, $pass)) {
                $t2 = microtime(true);
                error_log("LOGIN_DEBUG: is_valid_user() completed in " . number_format(($t2 - $t1), 4) . "s");
                
                $t3 = microtime(true);
                $uid = get_id_by_user($user);
                $t4 = microtime(true);
                error_log("LOGIN_DEBUG: get_id_by_user() completed in " . number_format(($t4 - $t3), 4) . "s");
                
                $t5 = microtime(true);
                $array = get_user_by_id($uid);
                $t6 = microtime(true);
                error_log("LOGIN_DEBUG: get_user_by_id() completed in " . number_format(($t6 - $t5), 4) . "s");
                
                $_SESSION['user'] = $array['username'];

                // If the user needs to change their password upon login
                if($array['change_password'])
                {
                    $_SESSION['first_login_uid'] = $uid;

                    if (encryption_extra()) {
                        // Load the extra
                        require_once realpath(
                            __DIR__ . "/extras/encryption/index.php"
                        );

                        // Get the current password encrypted with the temp key
                        check_user_enc($user, $pass);
                    }

                    // Put the posted password in the session before redirecting them to the reset page
                    $_SESSION["first_login_pass"] = $pass;

                    header("location: reset_password.php");
                    exit();
                }

                // Create the SimpleRisk instance ID if it doesn't already exist
                $t7 = microtime(true);
                create_simplerisk_instance_id();
                $t8 = microtime(true);
                error_log("LOGIN_DEBUG: create_simplerisk_instance_id() completed in " . number_format(($t8 - $t7), 4) . "s");

                // Set the user permissions
                $t9 = microtime(true);
                set_user_permissions($user);
                $t10 = microtime(true);
                error_log("LOGIN_DEBUG: set_user_permissions() completed in " . number_format(($t10 - $t9), 4) . "s");

                // Do a license check
                $t11 = microtime(true);
                simplerisk_license_check();
                $t12 = microtime(true);
                error_log("LOGIN_DEBUG: simplerisk_license_check() completed in " . number_format(($t12 - $t11), 4) . "s");

                // Get base url
                $t13 = microtime(true);
                $_SESSION["base_url"] = get_base_url();
                $t14 = microtime(true);
                error_log("LOGIN_DEBUG: get_base_url() completed in " . number_format(($t14 - $t13), 4) . "s");

                // Set login status
                $t15 = microtime(true);
                login($user, $pass);
                $t16 = microtime(true);
                error_log("LOGIN_DEBUG: login() completed in " . number_format(($t16 - $t15), 4) . "s");
                
                // End timing measurement for successful login
                $login_end = microtime(true);
                $login_duration = ($login_end - $login_start);
                error_log("LOGIN_DEBUG: Login SUCCESS - Total time: " . number_format($login_duration, 4) . " seconds for user: " . $user);
            }
            // If the user is not a valid user
            else {
                error_log("LOGIN_DEBUG: STEP 3: User validation failed - entering error handling for user: " . $user);
                error_log("LOGIN_DEBUG: STEP 3: Output buffer level at start of error handling: " . ob_get_level());
                
                // Security monitoring: Track failed login attempt with progressive delay
                if (file_exists(__DIR__ . '/includes/security_monitor.php')) {
                    error_log("LOGIN_DEBUG: Loading security monitor for user: " . $user);
                    require_once(__DIR__ . '/includes/security_monitor.php');
                    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
                    $result = detect_bruteforce($ip, $user);
                    error_log("LOGIN_DEBUG: Security monitor result for user: " . $user . " - delay: " . $result['delay_seconds'] . "s, block: " . ($result['should_block'] ? 'YES' : 'NO'));

                    // Apply progressive delay before proceeding
                    if ($result['delay_seconds'] > 0) {
                        sleep($result['delay_seconds']);
                    }

                    // Block IP if threshold exceeded
                    if ($result['should_block']) {
                        error_log("LOGIN_DEBUG: Blocking IP due to brute force: " . $ip);
                        block_ip($ip, 'Brute force attack detected');
                        http_response_code(429);
                        exit("Too many login attempts. Please try again later.");
                    }
                }

                // In case the login attempt fails we're checking the cause.
                // If it's because the user 'Does Not Exist' we're doing a dummy
                // validation to make sure we're using the same time on a non-existant
                // user as we'd use on an existing
                $user_type = get_user_type($user, false);
                error_log("LOGIN_DEBUG: User type check for user: " . $user . " - type: " . $user_type);
                if ($user_type === "DNE") {
                    error_log("LOGIN_DEBUG: Running fake validation for DNE user: " . $user);
                    fake_simplerisk_user_validity_check();
                }

                // Clear only authentication-related session data to prevent login failure loop
                // But preserve alert messages and other session data
                error_log("LOGIN_DEBUG: Starting failed login session cleanup for user: " . $user);
                $auth_keys = ['access', 'user', 'uid', 'base_url'];
                foreach ($auth_keys as $key) {
                    if (isset($_SESSION[$key])) {
                        unset($_SESSION[$key]);
                    }
                }
                $_SESSION["access"] = "denied";
                error_log("LOGIN_DEBUG: Session access set to denied for user: " . $user);

                // Generate new CSRF token for the next login attempt
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                error_log("LOGIN_DEBUG: New CSRF token generated for user: " . $user);

                // If case sensitive usernames are enabled
                if (get_setting("strict_user_validation") != 0)
                {
                    // Display an alert
                    set_alert(true, "bad", $escaper->escapeHtml($lang["InvalidUsernameOrPasswordCaseSensitive"]));
                    error_log("LOGIN_DEBUG: Alert set (case sensitive) for user: " . $user);
                }
                else {
                    set_alert(true, "bad", $escaper->escapeHtml($lang["InvalidUsernameOrPassword"]));
                    error_log("LOGIN_DEBUG: Alert set (normal) for user: " . $user);
                }

                // If the password attempt lockout is enabled
                if(get_setting("pass_policy_attempt_lockout") != 0) {
                    // Add the login attempt and block if necessary
                    add_login_attempt_and_block($user);
                }
                
                // End timing measurement for failed login
                $login_end = microtime(true);
                $login_duration = ($login_end - $login_start);
                error_log("LOGIN_DEBUG: Login FAILED - Total time: " . number_format($login_duration, 4) . " seconds for user: " . $user);
                
                // Redirect to ensure clean page render after failed login
                // This prevents white page issues and ensures alerts are displayed
                error_log("LOGIN_DEBUG: STEP 4: About to redirect after failed login for user: " . $user);
                error_log("LOGIN_DEBUG: STEP 4: Session state before redirect - access: " . ($_SESSION["access"] ?? "not set") . ", alerts: " . (isset($_SESSION['alerts']) ? "YES" : "NO"));
                error_log("LOGIN_DEBUG: STEP 4: Headers already sent: " . (headers_sent() ? "YES" : "NO"));
                error_log("LOGIN_DEBUG: STEP 4: Output buffer level before redirect: " . ob_get_level());
                
                // Ensure output buffer is clean before redirect
                if (ob_get_level() > 0) {
                    error_log("LOGIN_DEBUG: STEP 4: Cleaning output buffer before redirect");
                    ob_end_clean();
                }
                
                error_log("LOGIN_DEBUG: STEP 5: Redirecting after failed login for user: " . $user);
                error_log("LOGIN_DEBUG: STEP 5: Calling header() with Location: index.php");
                header("Location: index.php");
                error_log("LOGIN_DEBUG: STEP 5: Header() called, now calling exit()");
                exit();
            }
        }

        if (isset($_SESSION["access"]) && ($_SESSION["access"] == "1"))
        {
            error_log("LOGIN_DEBUG: User authenticated, checking redirect");
            // Select where to redirect the user next (prevent self-redirect loop)
            $target = select_redirect_url();
            error_log("LOGIN_DEBUG: Redirect target: " . $target . ", current script: " . basename($_SERVER['PHP_SELF']));
            if ($target !== "index.php") {
                error_log("LOGIN_DEBUG: Redirecting to: " . $target);
                header("Location: $target");
                exit();
            } else {
                error_log("LOGIN_DEBUG: No redirect - staying on index.php");
            }
        } else {
            error_log("LOGIN_DEBUG: User not authenticated - SESSION access: " . ($_SESSION["access"] ?? "not set"));
        }
        
        // Debug: Check if we should render login form
        error_log("LOGIN_DEBUG: Checking login form render - Session access: " . ($_SESSION["access"] ?? "not set"));
        $should_render_login = !isset($_SESSION["access"]) || $_SESSION["access"] != "1";
        error_log("LOGIN_DEBUG: Should render login form: " . ($should_render_login ? "YES" : "NO"));

        // If the user has already authorized and we are authorizing with multi factor
        if (isset($_SESSION["access"]) && ($_SESSION["access"] == "mfa"))
        {
            // If a response has been posted
            if (isset($_POST['authenticate']))
            {
                // If the mfa token matches
                if (does_mfa_token_match()) {

                    // still have to check if the user is locked out as failing MFA can now lock out the user
                    if (!is_user_locked_out($_SESSION['uid'])) {

                        // If the encryption extra is enabled
                        if (encryption_extra())
                        {
                            // Load the extra
                            require_once(realpath(__DIR__ . '/extras/encryption/index.php'));

                            // Check user enc
                            check_user_enc($user, $pass);
                        }

                        // Grant the user access
                        grant_access();

                        // Select where to redirect the user next
                        select_redirect();
                    } else {
                        // if the user failed the MFA too many times and got locked out
                        // will still be unable to get in even if finally gets the code right

                        // Destroy the session
                        session_destroy();

                        // get back to the login screen (prevent self-redirect)
                        if (basename($_SERVER['PHP_SELF']) !== 'index.php') {
                            header("Location: index.php");
                        }
                    }
                } elseif(get_setting("pass_policy_attempt_lockout") != 0) {
                    // Add the login attempt and block if necessary
                    add_login_attempt_and_block($_SESSION['user']);
                }
            }
        }

        // If the user has already been authorized and we need to verify their mfa
        if (isset($_SESSION["access"]) && $_SESSION["access"] == "mfa_verify")
        {
            // If a response has ben posted
            if (isset($_POST['verify']))
            {
                // If the MFA verification process worked
                if (process_mfa_verify())
                {
                    // Convert the user to use the core MFA going forward
                    enable_mfa_for_uid();

                    // If the encryption extra is enabled
                    if (encryption_extra())
                    {
                        // Load the extra
                        require_once(realpath(__DIR__ . '/extras/encryption/index.php'));

                        // Check user enc
                        check_user_enc($user, $pass);
                    }

                    // Grant the user access
                    grant_access();

                    // Select where to redirect the user next
                    select_redirect();
                }
            }
        }
    }

    // Set a global variable for the current app version, so we don't have to call a function every time
    $current_app_version = current_version("app");

    ?>
<!DOCTYPE html>
<html dir="ltr" lang="en" xml:lang="en">
    <head>
        <title>MBIT - Risk Management</title>
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta content="text/html; charset=UTF-8" http-equiv="Content-Type">
        
        <!-- Favicon icon -->
        <?php setup_favicon();?>
        
        <!-- Bootstrap CSS -->
        <link rel="stylesheet" href="css/style.min.css?<?= $current_app_version ?>" />

        <!-- jQuery CSS -->
        <link rel="stylesheet" href="vendor/node_modules/jquery-ui/dist/themes/base/jquery-ui.min.css?<?= $current_app_version ?>">

        <!-- extra css -->
        <link rel="stylesheet" href="vendor/components/font-awesome/css/fontawesome.min.css?<?= $current_app_version ?>">

        <!-- jQuery Javascript -->
        <script src="vendor/node_modules/jquery/dist/jquery.min.js?<?= $current_app_version ?>" id="script_jquery"></script>
        <script src="vendor/node_modules/jquery-ui/dist/jquery-ui.min.js?<?= $current_app_version ?>" id="script_jqueryui"></script>

        <!-- Bootstrap tether Core JavaScript -->
        <script src="vendor/node_modules/bootstrap/dist/js/bootstrap.bundle.min.js" defer></script>

    </head>
    <body>
        <div class="preloader">
            <div class="lds-ripple">
                <div class="lds-pos"></div>
                <div class="lds-pos"></div>
            </div>
        </div>
        <div id="main-wrapper" data-layout="vertical" data-navbarbg="skin5" data-sidebartype="none" data-sidebar-position="absolute" data-header-position="absolute" data-boxed-layout="full" data-function="login">
            <header class="topbar" data-navbarbg="skin5">
                <nav class="navbar top-navbar navbar-expand-md navbar-dark">
                    <div class="navbar-header">
                        <a class="navbar-brand" href="reports/index.php">
                            <img src="images/logo@2x.png" alt="homepage" class="logo"/>
                        </a>
                    </div>
                </nav>
            </header>
            <!-- ============================================================== -->
            <!-- Page wrapper  -->
            <div class="page-wrapper">
            	<div class="scroll-content">
            		<div class="content-wrapper">
                        <!-- container - It's the direct container of all the -->
                        <div class="content container-fluid">
<?php 
    // If the user has authenticated and now we need to authenticate with mfa
    if (isset($_SESSION["access"]) && $_SESSION["access"] == "mfa") {
?>
                            <div class="container login-form">
                                <div class="row">
                                    <div class="col-md-3"></div>
                                    <div class="col-md-6">
                                	    <form name='mfa' method='post' action=''>
<?php
                                            display_mfa_authentication_page();
?>
                                	    </form> 
                                    </div>
                                    <div class="col-md-3"></div>
                                </div>
                            </div>
<?php
    // If the user needs to verify the new MFA
    } else if(isset($_SESSION["access"]) && $_SESSION["access"] == "mfa_verify") {
?>
                            <div class="container login-form">
                                <div class="row">
                                    <div class="col-md-12">
                            		    <form name='mfa' method='post' action=''>
                                            <div class='card' style='margin-top: 43.8px;'>
                                                <div class='card-body'>
<?php
                                                    // Display the MFA verification page
                                                    display_mfa_verification_page();
?>
                            		            </div>
                                            </div>
                                        </form> 
                                    </div>
                                </div>
                            </div>
<?php
    // If the user has not authenticated
    } else if (!isset($_SESSION["access"]) || $_SESSION["access"] != "1") {
        error_log("LOGIN_DEBUG: Rendering login form - Session access: " . ($_SESSION["access"] ?? "not set"));
?>
                            <div class="container login-form">
                                <div class="row">
                                    <div class="col-md-3"></div>
                                    <div class="col-md-6">
                                        <h3>MBIT Risk Management</h3>
                                        <div class="card">
                                            <form class="loginForm" action="" method="post" name="authenticate">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                                <div class="card-body">
                                                    <h4 class="card-title"><?= $escaper->escapeHtml($lang['LogInHere']);?>:</h4>
                                                    <div class="form-group">
                                                        <label><?= $escaper->escapeHtml($lang['Username']);?></label>
                                                        <input type="text" class="form-control user" id="user" name="user" required />
                                                    </div>
                                                    <div class="form-group">
                                                        <label><?= $escaper->escapeHtml($lang['Password']);?></label>
                                                        <div class="password-container">
                                                            <input type="password" class="form-control pass" id="pass" name="pass" required />
                                                            <span id="eye-icon"><i class="fa fa-eye"></i></span>
                                                        </div>
                                                    </div>
<?php
        // If the custom authentication extra is enabled
        if (custom_authentication_extra()) {
            // If SSO Login is enabled or not set yet
            if (get_setting("GO_TO_SSO_LOGIN") === false || get_setting("GO_TO_SSO_LOGIN") === "1") {
                                                    // Display the SSO login link
?>                                                
													<p><a href="extras/authentication/login.php"><?= $escaper->escapeHtml($lang["GoToSSOLoginPage"]);?></a></p>
<?php
            }
        }
?>
                                                    <div class="form-group">
                                                    <div class="text-center"><!-- <p class='m-b-0'><a href="reset.php"><?= $escaper->escapeHtml($lang['ForgotYourPassword']);?></a></p> -->
                                                        
                                                          <!--  <button type="reset" class="btn btn-dark"><?= $escaper->escapeHtml($lang['Reset']);?></button> -->
                                                            <button type="submit" class="btn btn-submit" name="submit" value="submit"><?= $escaper->escapeHtml($lang['Login']);?></button>
                                                        </div>
                                                    </div>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                    <div class="col-md-3"></div>
                                </div>
                            </div>

<?php
    }
?>
                        </div>
                        <!-- End of content -->
                	</div>
                	<!-- End of content-wrapper -->
        		</div>
        		<!-- End of scroll-content -->
          	</div>
          <!-- End Page wrapper  -->
        </div>
        <!-- End Wrapper -->
<?php
    get_alert();
    setup_alert_requirements("");
    
    // Fallback: Ensure we always render something if we get here
    // This prevents white page issues
    if (!headers_sent()) {
        echo "<!-- Fallback render triggered -->\n";
    }
?>
    	<script>
            $(function() {

                // Show the password when the eye icon is clicked
                $("#eye-icon").on("mousedown", function() {

                    // Change the password input type to text so the password is visible
                    $("#pass").attr("type", "text");

                    // Change the eye icon to an eye slash icon
                    $("#eye-icon i").attr("class", "fa fa-eye-slash");

                });
    
                // Hide the password when the eye icon is released or the mouse leaves the icon
                $("#eye-icon").on("mouseup mouseleave", function() {

                    // Change the password input type back to password so the password is hidden
                    $("#pass").attr("type", "password");

                    // Change the eye slash icon back to an eye icon
                    $("#eye-icon i").attr("class", "fa fa-eye");

                });
                
        		// Fading out the preloader once everything is done rendering
                        console.log("DEBUG: Attempting to fade out preloader");
                        if (typeof $ !== 'undefined') {
                            $(".preloader").fadeOut();
                            console.log("DEBUG: Preloader fadeout successful");
                        } else {
                            console.log("DEBUG: jQuery not loaded, removing preloader manually");
                            document.querySelector('.preloader').style.display = 'none';
                        }

            });
    	</script>
    </body>
</html>
<?php
// Safety mechanism: Ensure we always output something
// This prevents white page issues
if (ob_get_level() > 0) {
    $content = ob_get_contents();
    if (empty($content) || strlen($content) < 100) {
        // If output is too short or empty, force render login form
        ob_clean();
        echo "<!DOCTYPE html><html><head><title>Login</title></head><body>";
        echo "<h3>Login Required</h3>";
        if (isset($_SESSION['alerts']) && !empty($_SESSION['alerts'])) {
            foreach ($_SESSION['alerts'] as $alert) {
                if ($alert['alert_type'] === 'bad') {
                    echo "<div style='color: red;'>" . htmlspecialchars($alert['alert_message']) . "</div>";
                }
            }
        }
        echo "<p><a href='index.php'>Click here to login</a></p>";
        echo "</body></html>";
    }
    ob_end_flush();
} else {
    // No output buffer, ensure we have some content
    if (!isset($_GET['rendered'])) {
        echo "<!-- Safety render -->";
    }
}

// Debug: Log final state
error_log("LOGIN_DEBUG: Page render completed - Session access: " . ($_SESSION["access"] ?? "not set"));
    } catch (Throwable $e) {
        error_log("FATAL ERROR in index.php: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
        http_response_code(500);
        echo "System error occurred. Please contact administrator.";
        exit;
    }
}