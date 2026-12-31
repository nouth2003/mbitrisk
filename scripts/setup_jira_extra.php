<?php
/**
 * Install schema and optionally activate Jira extra.
 *
 *   php scripts/setup_jira_extra.php --activate
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/setup_jira_extra.php --activate
 */
declare(strict_types=1);

$activate = in_array('--activate', $argv ?? [], true);

define('IN_SIMPLERISK', true);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';

$extra_index = realpath(__DIR__ . '/../extras/jira/index.php');
if ($extra_index === false || !is_readable($extra_index)) {
    fwrite(STDERR, "extras/jira/index.php not found. Deploy code-mbrisk/extras/jira first.\n");
    exit(1);
}

require_once $extra_index;

if (!jira_install_schema()) {
    fwrite(STDERR, "Failed to install jira_issues schema.\n");
    exit(1);
}
fwrite(STDOUT, "Schema: jira_issues OK\n");

if ($activate) {
    enable_jira_extra();
    fwrite(STDOUT, "Activated: jira_extra=" . (jira_extra() ? '1' : '0') . "\n");
} else {
    fwrite(STDOUT, "Skipped activation (pass --activate to enable).\n");
}

fwrite(STDOUT, "Version: " . jira_version() . "\n");
fwrite(STDOUT, "Configure: /admin/jira.php\n");

exit(0);
