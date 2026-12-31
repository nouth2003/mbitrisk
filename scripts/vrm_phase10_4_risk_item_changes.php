<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Phase 10.4 — Risk item change history tests.
 *
 * docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_4_risk_item_changes.php
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/version.php'));
require_once(realpath(__DIR__ . '/../vrm/includes/vrm_risk_item_changes.php'));

$ASSESSMENT_ID = 44;
$ADMIN_ID = 9;

$pass = 0;
$fail = 0;

function t(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

echo "=== Phase 10.4 Risk Item Change History ===\n";
echo 'APP_VERSION=' . APP_VERSION . PHP_EOL;

$mysqli = mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
$pdo = db_open();

$item = $pdo->query(
    "SELECT * FROM vendor_risk_items WHERE assessment_id={$ASSESSMENT_ID} ORDER BY id ASC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

$cleanup = static function () use ($mysqli, $pdo, $ASSESSMENT_ID, $item): void {
    mysqli_query(
        $mysqli,
        "DELETE FROM vrm_risk_item_changes
         WHERE assessment_id = {$ASSESSMENT_ID}
           AND created_at >= (NOW() - INTERVAL 1 HOUR)
           AND change_reason LIKE 'P104-%'"
    );
    mysqli_query(
        $mysqli,
        "DELETE FROM audit_logs
         WHERE entity_type='vendor_risk_item'
           AND action_type='VRM_RISK_ITEM_CHANGED'
           AND created_at >= (NOW() - INTERVAL 1 HOUR)"
    );
    if (is_array($item) && (int) ($item['id'] ?? 0) > 0) {
        $id = (int) $item['id'];
        $title = $pdo->quote((string) ($item['title'] ?? ''));
        $desc = $pdo->quote((string) ($item['description'] ?? ''));
        $mit = $pdo->quote((string) ($item['mitigation'] ?? ''));
        $imp = $pdo->quote((string) ($item['inherent_impact'] ?? 'Medium'));
        $lik = $pdo->quote((string) ($item['inherent_likelihood'] ?? 'Medium'));
        $pdo->exec(
            "UPDATE vendor_risk_items
             SET title={$title}, description={$desc}, mitigation={$mit},
                 inherent_impact={$imp}, inherent_likelihood={$lik}
             WHERE id={$id}"
        );
    }
};

try {
    t('changes table ready', vrm_risk_item_changes_table_ready($mysqli));
    t('APP_VERSION >= 20260769-001', version_compare(APP_VERSION, '20260769-001', '>='), APP_VERSION);
    t('fixture risk item exists', is_array($item) && (int) ($item['id'] ?? 0) > 0);

    if (!is_array($item)) {
        throw new RuntimeException('No risk item on assessment 44');
    }

    $risk_item_id = (int) $item['id'];
    $old = $item;
    $new = $item;
    $new['title'] = (string) ($item['title'] ?? 'Risk') . ' [P104]';
    $new['mitigation'] = trim((string) ($item['mitigation'] ?? '') . ' P104-mitigation');
    $new['inherent_impact'] = (($item['inherent_impact'] ?? '') === 'High') ? 'Medium' : 'High';
    $new['inherent_likelihood'] = (($item['inherent_likelihood'] ?? '') === 'High') ? 'Medium' : 'High';
    $new['residual_impact'] = $new['inherent_impact'];
    $new['residual_likelihood'] = $new['inherent_likelihood'];

    $n = vrm_record_risk_item_changes(
        $mysqli,
        $ASSESSMENT_ID,
        $risk_item_id,
        $ADMIN_ID,
        $old,
        $new,
        'P104-test'
    );
    t('records field changes', $n >= 3, "n={$n}");

    $list = vrm_list_risk_item_changes($mysqli, $ASSESSMENT_ID, 50);
    $fields = [];
    foreach ($list as $row) {
        if ((int) ($row['risk_item_id'] ?? 0) === $risk_item_id
            && (string) ($row['change_reason'] ?? '') === 'P104-test'
        ) {
            $fields[] = (string) ($row['field_name'] ?? '');
        }
    }
    t('tracks title', in_array('title', $fields, true));
    t('tracks mitigation', in_array('mitigation', $fields, true));
    t('tracks impact', in_array('impact', $fields, true));
    t('tracks likelihood', in_array('likelihood', $fields, true));
    t('tracks risk_score', in_array('risk_score', $fields, true), implode(',', $fields));

    $noChange = vrm_record_risk_item_changes(
        $mysqli,
        $ASSESSMENT_ID,
        $risk_item_id,
        $ADMIN_ID,
        $new,
        $new,
        'P104-noop'
    );
    t('noop produces zero rows', $noChange === 0);

    $audit = (int) $pdo->query(
        "SELECT COUNT(*) FROM audit_logs
         WHERE entity_type='vendor_risk_item' AND entity_id={$risk_item_id}
           AND action_type='VRM_RISK_ITEM_CHANGED'
           AND created_at >= (NOW() - INTERVAL 5 MINUTE)"
    )->fetchColumn();
    t('VRM_RISK_ITEM_CHANGED audit logged', $audit >= 1, "count={$audit}");

    $uiRows = vrm_list_risk_item_changes($mysqli, $ASSESSMENT_ID, 5);
    t('list has date/user/field shape', $uiRows !== []
        && isset($uiRows[0]['created_at'], $uiRows[0]['field_name'], $uiRows[0]['old_value'], $uiRows[0]['new_value']));
} catch (Throwable $e) {
    t('exception-free run', false, $e->getMessage());
} finally {
    $cleanup();
    mysqli_close($mysqli);
    db_close($pdo);
}

echo "=== RESULT: {$pass} PASS / {$fail} FAIL ===\n";
exit($fail > 0 ? 1 : 0);
