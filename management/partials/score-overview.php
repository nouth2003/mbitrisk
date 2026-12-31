<?php
// Check if access is authorized
if (!isset($_SESSION["access"]) || $_SESSION["access"] != "1")
{
  header("Location: ../../index.php");
  exit(0);
}

// Read access is gated by management/view.php (risk.view capability).

?>


    <div class="overview-container">
        <?php
            include(realpath(__DIR__ . '/overview.php'));
        ?>
    </div>
