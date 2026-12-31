<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/require_admin.php'));
require_once(realpath(__DIR__ . '/../includes/ce_control_library_db.php'));

ce_control_library_migrate_schema_if_needed();

$count = ce_control_library_translations_migrate_seed_if_needed();

if (function_exists('set_setting')) {
    set_setting('ce_control_library_i18n_seeded', '1');
}

set_alert(true, 'good', 'CE Control Library i18n migration completed. Seeded translation rows: ' . (int) $count);
refresh('import_controls.php');
