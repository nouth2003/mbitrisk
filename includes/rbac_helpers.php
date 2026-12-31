<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Log RBAC legacy / compatibility code paths for migration tracking.
 *
 * @param string $message Short description
 * @param array  $context  user_id, function, risk_id, cycle_id, approval_id, etc.
 */
function log_rbac_warning($message, $context = []) {
    error_log('[RBAC WARNING] ' . $message . ' ' . json_encode($context));
}
