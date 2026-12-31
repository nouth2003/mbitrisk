<?php
/* One-off / idempotent migration for CE Control Library i18n translations. */

require_once realpath(__DIR__ . '/../includes/ce_control_library_db.php');

ce_control_library_migrate_schema_if_needed();
$count = ce_control_library_translations_migrate_seed_if_needed();

echo "CE Control Library i18n migration complete. Seeded rows: {$count}\n";
