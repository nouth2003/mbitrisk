<?php
require_once realpath(__DIR__ . '/require_admin.php');
require_once realpath(__DIR__ . '/../includes/middleware.php');
if (!enforce_rbac_role('GLOBAL_ADMIN')) {
    header('Location: /admin/index.php');
    exit;
}
$_GET['format'] = 'download';
require_once realpath(__DIR__ . '/../scripts/export_rbac_evidence.php');
