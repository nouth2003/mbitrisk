<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
     * License, v. 2.0. If a copy of the MPL was not distributed with this
     * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    $debug_upgrade = isset($_GET['debug']) && $_GET['debug'] == '1';
    if ($debug_upgrade) {
        @ini_set('display_errors', '1');
        @ini_set('display_startup_errors', '1');
        error_reporting(E_ALL);
        error_log('[admin/upgrade.php] debug=1 start');
    }

    require_once(realpath(__DIR__ . '/../includes/functions.php'));
    require_once(realpath(__DIR__ . '/../includes/display.php'));
    require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
    require_once(realpath(__DIR__ . '/../includes/config.php'));
    require_once(realpath(__DIR__ . '/../includes/upgrade.php'));
    require_once(realpath(__DIR__ . '/../includes/alerts.php'));
    require_once(realpath(__DIR__ . '/../includes/rbac_unified.php'));
    require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

    /**
     * Upgrade UI: only users with unified system_admin via rbac_can().
     */
    function upgrade_user_is_system_admin(int $user_id): bool
    {
        return $user_id > 0 && rbac_can($user_id, 'system_admin');
    }

    function upgrade_session_is_system_admin(): bool
    {
        return upgrade_user_is_system_admin((int) ($_SESSION['uid'] ?? 0));
    }

    /**
     * Valid deployment API key: bind session to first enabled system_admin for RBAC checks.
     */
    function upgrade_authorize_api_key(): bool
    {
        $db = db_open();
        $stmt = $db->query(
            "SELECT u.value FROM user u
             INNER JOIN role_scopes rs ON rs.user_id = u.value
             INNER JOIN roles r ON r.id = rs.role_id AND r.is_system_admin = 1
             WHERE u.enabled = 1
             LIMIT 1"
        );
        $admin_id = (int) ($stmt->fetchColumn() ?: 0);
        db_close($db);

        if ($admin_id <= 0 || !upgrade_user_is_system_admin($admin_id)) {
            return false;
        }

        $_SESSION['uid'] = $admin_id;
        $_SESSION['access'] = '1';

        return true;
    }

    // Add various security headers
    add_security_headers();

    if (!isset($_SESSION)) {
        // Start the session
        $parameters = [
            "lifetime" => 0,
            "path" => "/",
            "domain" => "",
            "secure" => isset($_SERVER["HTTPS"]),
            "httponly" => true,
            "samesite" => "Strict",
        ];
        session_set_cookie_params($parameters);

        session_name('SimpleRiskDBUpgrade');
        session_start();
    }

    // Include the language file
    // Ignoring detections related to language files
    // @phan-suppress-next-line SecurityCheck-PathTraversal
    require_once(language_file());
    
    // Set a global variable for the current app version, so we don't have to call a function every time
    $current_app_version = current_version("app");

    csrf_init();

    // Check for session timeout or renegotiation
    session_check();

    // If the user requested a logout
    if (isset($_GET['logout']) && $_GET['logout'] == "true") {
        // Log the user out
        upgrade_logout();
    }

    // If the login form was posted
    if (isset($_POST['submit'])) {
        $user = $_POST['user'];
        $pass = $_POST['pass'];
        // If the user is valid
        if (is_valid_user($user, $pass, true)) {
            // Set the user permissions
            set_user_permissions($user, true);
            
            if (upgrade_session_is_system_admin()) {
                $_SESSION["access"] = "1";
            } else {
                // Display an alert
                set_alert(true, "bad", "You need to log in as an administrative user in order to upgrade the database.");
                // Deny access
                $_SESSION["access"] = "denied";
            }

        // The user was not valid
        } else {
            // If case sensitive usernames are enabled
            if (get_setting("strict_user_validation") != 0) {
                // Display an alert
                set_alert(true, "bad", $escaper->escapeHtml($lang["InvalidUsernameOrPasswordCaseSensitive"]));
            } else {
                set_alert(true, "bad", $escaper->escapeHtml($lang["InvalidUsernameOrPassword"]));
            }
            
            // Deny access
            $_SESSION["access"] = "denied";
        }
    }
    // If an API key is set and is valid
    if (isset($_GET['key']) && check_valid_key($_GET['key'])) {
        if (!upgrade_authorize_api_key()) {
            $_SESSION["access"] = "denied";
            set_alert(true, "bad", "API key is valid but no system administrator account is available for upgrade authorization.");
        }
    }
?>
<!DOCTYPE html>
<html dir="ltr" lang="en" xml:lang="en">
    <head>
        <title>MBIT: Risk Management</title>
        <meta http-equiv="X-UA-Compatible" content="IE=10,9,7,8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta content="text/html; charset=UTF-8" http-equiv="Content-Type">
          
        <!-- Favicon icon -->
        <?php setup_favicon("..");?>
        
        <!-- Bootstrap CSS -->
        <link rel="stylesheet" href="../css/style.min.css?<?= $current_app_version ?>" />

        <!-- jQuery CSS -->
        <link rel="stylesheet" href="../vendor/node_modules/jquery-ui/dist/themes/base/jquery-ui.min.css?<?= $current_app_version ?>">

        <!-- extra css -->

        <link rel="stylesheet" href="../vendor/components/font-awesome/css/fontawesome.min.css?<?= $current_app_version ?>">

        <!-- jQuery Javascript -->
        <script src="../vendor/node_modules/jquery/dist/jquery.min.js?<?= $current_app_version ?>" id="script_jquery"></script>
        <script src="../vendor/node_modules/jquery-ui/dist/jquery-ui.min.js?<?= $current_app_version ?>" id="script_jqueryui"></script>

        <!-- Bootstrap tether Core JavaScript -->
        <script src="../vendor/node_modules/bootstrap/dist/js/bootstrap.bundle.min.js" defer></script>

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
                <nav class="navbar top-navbar navbar-expand-md navbar-dark justify-content-between">
                    <div class="navbar-header">
                        <a class="navbar-brand" href="../reports/index.php">
                            <img src="../images/logo@2x.png" alt="homepage" class="logo"/>
                        </a>
                    </div>
                    <div class="navbar-content">
                        <ul class="nav"> 
                            <li>
                                <a class="text-white" href="upgrade.php">Database Upgrade Script</a>
                            </li>
                            <li>
                                <a class="text-white mx-4" href="upgrade.php?logout=true"><i class="fa fa-power-off m-r-5"></i>Logout</a>
                            </li>
                        </ul>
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
                            <div class="container login-form">
                                <div class="row">
                                    <div class="col-md-3"></div>
                                    <div class="col-md-6">

<?php
    // If access was not granted display the login form
    if (!isset($_SESSION["access"]) || $_SESSION["access"] != "1") {
    
                                        // Display the login form
                                        display_login_form();
    
    } else if (upgrade_session_is_system_admin()) {

        // If CONTINUE was not pressed
        if (!isset($_POST['upgrade_database'])) {
            
                                        // Display the upgrade information
                                        display_upgrade_info();

        // Otherwise, CONTINUE was pressed
        } else {

            // Make sure long-running upgrades can stream output and not appear to hang
            @set_time_limit(600);
            @ini_set('output_buffering', 'off');
            @ini_set('zlib.output_compression', '0');
            @ini_set('implicit_flush', '1');
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
            @ob_implicit_flush(true);
            if (function_exists('apache_setenv')) {
                @apache_setenv('no-gzip', '1');
                @apache_setenv('dont-vary', '1');
            }
            
            echo "
                                        <div class='card' style='margin-top: 43.8px; '>
                                            <div class='card-body'>
            ";

                                                echo "<p>Starting database upgrade...</p>\n";
                                                @ob_flush();
                                                @flush();

                                                // Upgrade the database
                                                upgrade_database();

                                                // Ensure current/target likelihood/impact columns exist on risk_scoring
                                                echo "<p>Ensuring risk_scoring has current/target likelihood/impact columns...</p>\n";
                                                @ob_flush();
                                                @flush();

                                                $db = db_open();
                                                try {
                                                    if (!field_exists_in_table('current_impact', 'risk_scoring')) {
                                                        echo "Adding current_impact field to risk_scoring table.<br />\n";
                                                        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `current_impact` INT NULL AFTER `CLASSIC_impact`;");
                                                        $stmt->execute();
                                                    }
                                                    if (!field_exists_in_table('current_likelihood', 'risk_scoring')) {
                                                        echo "Adding current_likelihood field to risk_scoring table.<br />\n";
                                                        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `current_likelihood` INT NULL AFTER `current_impact`;");
                                                        $stmt->execute();
                                                    }
                                                    if (!field_exists_in_table('target_impact', 'risk_scoring')) {
                                                        echo "Adding target_impact field to risk_scoring table.<br />\n";
                                                        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `target_impact` INT NULL AFTER `current_likelihood`;");
                                                        $stmt->execute();
                                                    }
                                                    if (!field_exists_in_table('target_likelihood', 'risk_scoring')) {
                                                        echo "Adding target_likelihood field to risk_scoring table.<br />\n";
                                                        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `target_likelihood` INT NULL AFTER `target_impact`;");
                                                        $stmt->execute();
                                                    }

                                                    // Backfill existing rows so views/saves behave consistently
                                                    if (field_exists_in_table('current_impact', 'risk_scoring')
                                                        && field_exists_in_table('current_likelihood', 'risk_scoring')
                                                        && field_exists_in_table('target_impact', 'risk_scoring')
                                                        && field_exists_in_table('target_likelihood', 'risk_scoring')) {
                                                        echo "Backfilling current/target likelihood/impact values (from CLASSIC_* where missing).<br />\n";
                                                        $stmt = $db->prepare("
                                                            UPDATE risk_scoring
                                                            SET
                                                                current_likelihood = COALESCE(current_likelihood, CLASSIC_likelihood),
                                                                current_impact = COALESCE(current_impact, CLASSIC_impact),
                                                                target_likelihood = COALESCE(target_likelihood, current_likelihood, CLASSIC_likelihood),
                                                                target_impact = COALESCE(target_impact, current_impact, CLASSIC_impact)
                                                        ");
                                                        $stmt->execute();
                                                    }
                                                } finally {
                                                    db_close($db);
                                                }

                                                // Ensure risk-level CIA impact metadata fields exist on risks
                                                echo "<p>Ensuring risks has CIA impact metadata fields...</p>\n";
                                                @ob_flush();
                                                @flush();

                                                $db = db_open();
                                                try {
                                                    if (!field_exists_in_table('confidentiality_impact', 'risks')) {
                                                        echo "Adding confidentiality_impact field to risks table.<br />\n";
                                                        $stmt = $db->prepare("ALTER TABLE `risks` ADD `confidentiality_impact` INT NULL AFTER `notes`;");
                                                        $stmt->execute();
                                                    }
                                                    if (!field_exists_in_table('integrity_impact', 'risks')) {
                                                        echo "Adding integrity_impact field to risks table.<br />\n";
                                                        $stmt = $db->prepare("ALTER TABLE `risks` ADD `integrity_impact` INT NULL AFTER `confidentiality_impact`;");
                                                        $stmt->execute();
                                                    }
                                                    if (!field_exists_in_table('availability_impact', 'risks')) {
                                                        echo "Adding availability_impact field to risks table.<br />\n";
                                                        $stmt = $db->prepare("ALTER TABLE `risks` ADD `availability_impact` INT NULL AFTER `integrity_impact`;");
                                                        $stmt->execute();
                                                    }
                                                } finally {
                                                    db_close($db);
                                                }

                                                // Ensure review cycle lookup tables exist
                                                echo "<p>Ensuring review cycle center & framework lookup tables...</p>\n";
                                                @ob_flush();
                                                @flush();

                                                $db = db_open();
                                                try {
                                                    if (!table_exists('review_cycle_centers')) {
                                                        echo "Creating review_cycle_centers table.<br />\n";
                                                        $stmt = $db->prepare("
                                                            CREATE TABLE `review_cycle_centers` (
                                                                `value` INT(11) NOT NULL AUTO_INCREMENT,
                                                                `name` VARCHAR(255) NOT NULL,
                                                                PRIMARY KEY (`value`)
                                                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
                                                        ");
                                                        $stmt->execute();

                                                        // Seed from existing data
                                                        if (table_exists('risk_review_cycles')) {
                                                            echo "Seeding review_cycle_centers from existing data.<br />\n";
                                                            $stmt = $db->prepare("
                                                                INSERT IGNORE INTO `review_cycle_centers` (`name`)
                                                                SELECT DISTINCT `center_name` FROM `risk_review_cycles`
                                                                WHERE `center_name` != '' AND `center_name` IS NOT NULL
                                                            ");
                                                            $stmt->execute();
                                                        }
                                                    }

                                                    if (!table_exists('review_cycle_frameworks')) {
                                                        echo "Creating review_cycle_frameworks table.<br />\n";
                                                        $stmt = $db->prepare("
                                                            CREATE TABLE `review_cycle_frameworks` (
                                                                `value` INT(11) NOT NULL AUTO_INCREMENT,
                                                                `name` VARCHAR(255) NOT NULL,
                                                                PRIMARY KEY (`value`)
                                                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
                                                        ");
                                                        $stmt->execute();

                                                        echo "Seeding review_cycle_frameworks with defaults.<br />\n";
                                                        $stmt = $db->prepare("INSERT INTO `review_cycle_frameworks` (`name`) VALUES ('ISO/IEC 27001:2022'), ('SWIFT CSP'), ('NIST CSF'), ('PCI DSS')");
                                                        $stmt->execute();
                                                    }

                                                    if (!table_exists('review_cycle_to_framework')) {
                                                        echo "Creating review_cycle_to_framework junction table.<br />\n";
                                                        $stmt = $db->prepare("
                                                            CREATE TABLE `review_cycle_to_framework` (
                                                                `review_cycle_id` INT(11) NOT NULL,
                                                                `framework_id` INT(11) NOT NULL,
                                                                PRIMARY KEY (`review_cycle_id`, `framework_id`),
                                                                FOREIGN KEY (`review_cycle_id`) REFERENCES `risk_review_cycles`(`id`) ON DELETE CASCADE,
                                                                FOREIGN KEY (`framework_id`) REFERENCES `review_cycle_frameworks`(`value`) ON DELETE CASCADE
                                                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
                                                        ");
                                                        $stmt->execute();
                                                    }
                                                } finally {
                                                    db_close($db);
                                                }

                                                echo "<p>Database upgrade complete. Converting tables to InnoDB...</p>\n";
                                                @ob_flush();
                                                @flush();

                                                // Convert tables to InnoDB
                                                convert_tables_to_innodb();

                                                echo "<p>Converting tables to utf8mb4...</p>\n";
                                                @ob_flush();
                                                @flush();

                                                // Convert tables to utf8_general_ci
                                                convert_tables_to_utf8();

                                                echo "<p>Finalizing...</p>\n";
                                                @ob_flush();
                                                @flush();

                                                // Display the clear cache warning
                                                display_cache_clear_warning();

            echo "
                                                <span class='d-block m-t-25'>!-- " . $escaper->escapeHtml($lang['UPGRADECOMPLETED']) . " --!</span>
                                            </div>
                                        </div>
            ";
        }
    }
?>
                                    </div>
                                    <div class="col-md-3"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
<?php
        // Get any alert messages
        get_alert();
        setup_alert_requirements("..");
?>
    	<script>
        	$(function() {
        		// Fading out the preloader once everything is done rendering
        		$(".preloader").fadeOut();
            });
    	</script>
    </body>
</html>