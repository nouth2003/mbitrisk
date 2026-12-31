<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required configuration files
require_once(realpath(__DIR__ . '/config.php'));
require_once(realpath(__DIR__ . '/cvss.php'));
require_once(realpath(__DIR__ . '/services.php'));
require_once(realpath(__DIR__ . '/alerts.php'));

// Include the language file
// Ignoring detections related to language files
// @phan-suppress-next-line SecurityCheck-PathTraversal
require_once(language_file());
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

/****************************
 * FUNCTION: GET FRAMEWORKS *
 * $status
 *      1: active
 *      2: inactive
 ****************************/
function get_frameworks($status = false, $decrypt_name=true, $decrypt_description=true, $order = 'order')
{
    global $escaper;

    // Open the database connection
    $db = db_open();

    if($status === false){
        $stmt = $db->prepare("SELECT a.value id, a.* FROM frameworks a ORDER BY `order` ASC");
    }else{
        $stmt = $db->prepare("SELECT a.value id, a.* FROM frameworks a WHERE `status`=:status ORDER BY `order` ASC");
        $stmt->bindParam(":status", $status, PDO::PARAM_INT);
    }
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll(PDO::FETCH_ASSOC|PDO::FETCH_UNIQUE);

    // For each framework
    foreach ($array as $key => &$framework)
    {
        if($decrypt_name)
        {
            // Try to decrypt the framework name
            $framework['name'] = try_decrypt($framework['name']);
        }
        
        if($decrypt_description)
        {
            // Try to decrypt the framework description
            $framework['description'] = try_decrypt($framework['description']);
        }
    }

    // If the order is name
    if ($order == "name")
    {
        // Get the name keys
        $keys = array_column($array, 'name');

        // Sort the array by name
        array_multisort($keys, SORT_ASC, $array);
    }
    
    // Close the database connection
    db_close($db);

    return $array;
}

/*********************************
 * FUNCTION: MAKE TREE STRUCTURE *
 *********************************/
function makeTree($olds, $parent, &$news, &$count=0){
    foreach($olds as $old){
        if($old['parent'] == $parent){
            makeTree($olds, $old['value'], $old, $count);
            if(!isset($news['children']))
                $news['children'] = array();
            $count++;
            array_push($news['children'], $old);
        }
    }
}

/***********************************************
 * FUNCTION: GET FRAMEWORK DATA IN TREE FORMAT *
 ***********************************************/
function get_frameworks_as_treegrid($status) {
    global $escaper;

    $complianceforge_scf_framework_id = complianceforge_scf_extra() ? (int)get_setting('complianceforge_scf_framework_id', 0) : 0;

    $frameworks = get_frameworks($status);

    foreach($frameworks as &$framework){
        $framework_value = (int)$framework['value'];
        $framework['name'] = $escaper->escapeHtml($framework['name']);
        $framework['actions'] = "
            <div class='d-flex justify-content-center align-items-center w-100'>
                <a class='framework-block--edit' data-id='{$framework_value}'>
                    <i class='fa fa-edit'></i>
                </a>" .
        (  // The root complianceforge framework can't be deleted
            $complianceforge_scf_framework_id && $complianceforge_scf_framework_id === $framework_value ? "" : "
                <a class='framework-block--delete' data-id='{$framework_value}'>
                    <i class='fa fa-trash'></i>
                </a>"
        ) . "
            </div>";
    }
    // unset the loop's variable if it was used for addressing the elements by reference
    unset($framework);

    if($status == 1) {
        $results = [];
        $count = 0;
        makeTree($frameworks, 0, $results, $count);
        return ['totalCount' => $count, 'rows' => isset($results['children']) ? $results['children'] : []];
    } else {
        return ['totalCount' => count($frameworks), 'rows' => [...$frameworks]];
    }
}

/*********************************
 * FUNCTION: GET FRAMEWORK BY ID *
 *********************************/
function get_framework($framework_id){
    // Open the database connection
    $db = db_open();

    // Query the database
    $stmt = $db->prepare("SELECT * FROM `frameworks` WHERE `value` = :framework_id");
    $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);

    $stmt->execute();
    
    $framework = $stmt->fetch(PDO::FETCH_ASSOC);

    // Close the database connection
    db_close($db);
    
    if($framework){
        // Try to decrypt the framework name
        $framework['name'] = try_decrypt($framework['name']);
        
        // Try to decrypt the framework description
        $framework['description'] = try_decrypt($framework['description']);
        // If customization extra is enabled
        if(customization_extra())
        {
            // Include the extra
            require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
            $custom_values = get_custom_value_by_row_id($framework['value'], "framework");
            $framework['custom_values'] = $custom_values;
        }

        return $framework;
    }
    else{
        return false;
    }
}

/***************************************************
 * FUNCTION: GET PARENT FRAMEWORKS BY FRAMEWORK ID *
 ***************************************************/
function get_parent_frameworks($frameworks, $framework_id, &$news){
    if($framework_id == 0){
        return;
    }
    foreach($news as $newRow)
    {
        if($framework_id == $newRow['value']){
            return;
        }
    }
    foreach($frameworks as $framework){
        if($framework['value'] == $framework_id){
            array_unshift($news, $framework);
            get_parent_frameworks($frameworks, $framework['parent'], $news);
            break;
        }
    }
}

/*************************************
 * FUNCTION: UPDATE FRAMEWORK STATUS *
 *************************************/
function update_framework_status($status, $framework_id)
{
    $frameworks = get_frameworks();
    
    // Open the database connection
    $db = db_open();
    
    $result_ids = [];
    
    $framework = get_framework($framework_id);

    // If framework is inactive
    if($status == 2){
        $results = array();
        makeTree($frameworks, $framework_id, $results);
        array_walk_recursive($results,  function($value, $key) use($status, $db, &$result_ids){
            if($key == "value"){
                
                // Query the database
                $stmt = $db->prepare("UPDATE `frameworks` SET `status` = :status WHERE `value` = :framework_id");
                $stmt->bindParam(":framework_id", $value, PDO::PARAM_INT);
                $stmt->bindParam(":status", $status, PDO::PARAM_INT);
                
                // Update status
                $stmt->execute();
                
                $result_ids[] = $value;
            }
        });
        // Query the database
        $stmt = $db->prepare("UPDATE `frameworks` SET `status` = :status WHERE `value` = :framework_id");
        $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
        $stmt->bindParam(":status", $status, PDO::PARAM_INT);
        $stmt->execute();
        
        $result_ids[] = $framework_id;
    }
    // If framework is active
    elseif($status == 1){
        $results = array();
        
        get_parent_frameworks($frameworks, $framework['parent'], $results);
        
        if($results){
            array_push($results, $framework);
            array_walk_recursive($results,  function($value, $key) use($status, $db, &$result_ids){
                if($key == "value"){

                    // Query the database
                    $stmt = $db->prepare("UPDATE `frameworks` SET `status` = :status WHERE `value` = :framework_id");
                    $stmt->bindParam(":framework_id", $value, PDO::PARAM_INT);
                    $stmt->bindParam(":status", $status, PDO::PARAM_INT);
                    
                    // Update status
                    $stmt->execute();
                    
                    $result_ids[] = $value;
                }
            });
            if($results[0]['parent'] != 0){
                // Query the database
                $stmt = $db->prepare("UPDATE `frameworks` SET `parent`=0 WHERE `value` = :framework_id");
                $stmt->bindParam(":framework_id", $results[0]['value'], PDO::PARAM_INT);
                $stmt->execute();
            }
        }else{
            // Query the database
            $stmt = $db->prepare("UPDATE `frameworks` SET `parent`=0, `status` = :status WHERE `value` = :framework_id");
            $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
            $stmt->bindParam(":status", $status, PDO::PARAM_INT);
            $stmt->execute();

            $result_ids[] = $framework_id;
        }

    }

    // Close the database connection
    db_close($db);

    if($status == 1){
        $message = "A framework named \"{$framework['name']}\" was activated by the \"" . $_SESSION['user'] . "\" user.";
    }
    elseif($status == 2){
        $message = "A framework named \"{$framework['name']}\" was deactivated by the \"" . $_SESSION['user'] . "\" user.";
    }
    write_log($framework_id+1000, $_SESSION['uid'], $message, 'framework');

    return $result_ids;
}

/*************************************
 * FUNCTION: UPDATE FRAMEWORK PARENT *
 *************************************/
function update_framework_parent($parent, $framework_id)
{
    // Open the database connection
    $db = db_open();

    // Query the database
    $stmt = $db->prepare("UPDATE `frameworks` SET `parent` = :parent WHERE `value` = :framework_id");
    $stmt->bindParam(":parent", $parent, PDO::PARAM_INT);
    $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);

    $stmt->execute();

    // Close the database connection
    db_close($db);
}

/**********************************
 * FUNCTION: GET FRAMEWORKS COUNT *
 **********************************/
function get_frameworks_count($status)
{
    $db = db_open();
    $stmt = $db->prepare("SELECT count(*) FROM `frameworks` WHERE `status` = :status;");
    $stmt->bindParam(":status", $status);
    $stmt->execute();

    // Store the list in the array
    $count = (int)$stmt->fetchColumn();

    // Close the database connection
    db_close($db);

    return $count;
}

/**********************************
 * FUNCTION: GET FRAMEWORKS COUNT *
 **********************************/
/**
 * REM-01 (AUD-F-001): Build fail-closed CmScopeService JOIN + WHERE for Legacy Controls.
 * Applies whenever cm_legacy_control_registry exists; never trusts client-supplied scope params.
 *
 * @return array{join:string,where:string}
 */
function governance_legacy_scope_clause(PDO $db, ?int $uid = null, string $fcAlias = 't1'): array {
    if (!function_exists('table_exists') || !table_exists('cm_legacy_control_registry')) {
        return ['join' => '', 'where' => ''];
    }
    $effectiveUid = $uid !== null ? $uid : (int) ($_SESSION['uid'] ?? 0);
    if ($effectiveUid <= 0) {
        return ['join' => '', 'where' => ' AND 1=0'];
    }
    require_once realpath(__DIR__ . '/cm/CmScopeService.php');
    $scopeSql = \Cm\CmScopeService::legacyControlWhereSql($db, $effectiveUid, 'lcr_sc');
    return [
        'join' => " INNER JOIN `cm_legacy_control_registry` lcr_sc ON lcr_sc.framework_control_id = {$fcAlias}.id ",
        'where' => " AND ({$scopeSql}) ",
    ];
}

function get_framework_controls_count($deleted = false, $uid = null) {
    $db = db_open();
    $excludeBridge = (function_exists('field_exists_in_table') && field_exists_in_table('control_origin', 'framework_controls'))
        ? " AND COALESCE(fc.`control_origin`, '') <> 'cm_bridge'"
        : '';
    $scopeClause = governance_legacy_scope_clause($db, $uid !== null ? (int) $uid : null, 'fc');
    $stmt = $db->prepare("SELECT count(1) FROM `framework_controls` fc{$scopeClause['join']} WHERE fc.`deleted` = :deleted{$excludeBridge}{$scopeClause['where']};");
    $stmt->bindParam(":deleted", $deleted);
    $stmt->execute();
    
    $count = (int)$stmt->fetchColumn();
    
    db_close($db);
    return $count;
}

/********************************
 * FUNCTION: GET FRAMEWORK TABS *
 ********************************/
function get_framework_tabs($status) {
    global $lang, $escaper;
    
    echo "
        <table class='framework-table-{$status}'>
            <thead>
                <th data-options=\"field:'name'\" width='20%'>{$escaper->escapeHtml($lang['FrameworkName'])}</th>
                <th data-options=\"field:'description'\" width='70%'>{$escaper->escapeHtml($lang['FrameworkDescription'])}</th>
                <th data-options=\"field:'actions'\" width='10%'>{$escaper->escapeHtml($lang['Actions'])}</th>
            </thead>
        </table>
    ";
} 

/**************************************************
 * FUNCTION: GET FRAMEWORK CONTROLS DROPDOWN DATA *
 **************************************************/
function get_framework_controls_dropdown_data()
{
    // Open the database connection
    $db = db_open();
    $sql = "
        SELECT
            `fc`.`id`, `fc`.`short_name`, `fc`.`long_name`
        FROM
            `framework_controls` fc
        WHERE
            `fc`.`deleted` = 0
    ORDER BY
        `fc`.`short_name`
        ;
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute();

    // Get the list in the array
    $controls = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    return $controls;
}

/*********************************************
 * FUNCTION: GET GOVERNANCE RISK STATUS LIST *
 *********************************************/
function get_governance_risk_status_options()
{
    $db = db_open();
    $scope_filter = get_risk_scope_filter($_SESSION['uid']);
    $stmt = $db->prepare("SELECT DISTINCT `status` FROM `risks` WHERE `status` IS NOT NULL AND TRIM(`status`) != '' AND " . $scope_filter . " ORDER BY `status` ASC;");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
    db_close($db);

    $options = [];
    foreach ($rows as $status) {
        $options[] = ["value" => $status, "name" => $status];
    }

    return $options;
}

/***************************************
 * FUNCTION: GET GOVERNANCE TEAM LIST  *
 ***************************************/
function get_governance_team_options()
{
    $db = db_open();
    $stmt = $db->prepare("SELECT `value`, `name` FROM `team` ORDER BY `name` ASC;");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return $rows;
}

/****************************************
 * FUNCTION: GET GOVERNANCE OWNER LIST  *
 ****************************************/
function get_governance_owner_options()
{
    $db = db_open();
    $stmt = $db->prepare("SELECT `value`, `name` FROM `user` ORDER BY `name` ASC;");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as &$row) {
        if (isset($row['name'])) {
            $row['name'] = try_decrypt($row['name']);
        }
    }
    unset($row);

    return $rows;
}

/**********************************************
 * FUNCTION: GET GOVERNANCE RISKS BY FILTER   *
 **********************************************/
function get_governance_risks_by_filter($risk_status = "all", $risk_team = "all", $risk_owner = "all", $current_score_min = "", $current_score_max = "")
{
    $db = db_open();

    $risk_scoring_fk = 'id';
    try {
        $fk_stmt = $db->prepare("SHOW COLUMNS FROM `risk_scoring` LIKE 'risk_id'");
        $fk_stmt->execute();
        if ($fk_stmt->fetch(PDO::FETCH_ASSOC)) {
            $risk_scoring_fk = 'risk_id';
        }
    } catch (PDOException $e) {
        // Keep default 'id' if detection fails.
    }

    $target_col = 'residual_risk_new';
    if (function_exists('field_exists_in_table') && field_exists_in_table('target_risk', 'risk_scoring')) {
        $target_col = 'target_risk';
    }

    // Prefer the denormalized cached target score from `risks` when available.
    $has_target_denorm = function_exists('field_exists_in_table') && field_exists_in_table('risk_score_target', 'risks');
    $target_denorm_select = $has_target_denorm ? ', r.risk_score_target' : '';

    $sql = "
        SELECT
            r.id,
            r.risk_code,
            r.subject,
            r.status,
            r.submission_date,
            rs.scoring_method,
            rs.CLASSIC_likelihood,
            rs.CLASSIC_impact,
            rs.current_likelihood,
            rs.current_impact,
            rs.target_likelihood,
            rs.target_impact,
            rs.calculated_risk,
            rs.current_risk,
            rs.{$target_col} AS residual_risk_new
            {$target_denorm_select},
            u.name AS owner_name,
            GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ', ') AS team_names
        FROM risks r
            LEFT JOIN risk_scoring rs ON r.id = rs.{$risk_scoring_fk}
            LEFT JOIN user u ON r.owner = u.value
            LEFT JOIN risk_to_team rtt ON r.id = rtt.risk_id
            LEFT JOIN team t ON rtt.team_id = t.value
        WHERE 1
    ";

    $params = [];

    if (is_array($risk_status)) {
        $risk_status = array_values(array_filter($risk_status, function ($s) {
            return $s !== 'all' && $s !== '' && $s !== null;
        }));
        if (!empty($risk_status)) {
            $placeholders = [];
            foreach ($risk_status as $i => $val) {
                $ph = ":status_{$i}";
                $placeholders[] = $ph;
                $params[$ph] = $val;
            }
            $sql .= " AND r.status IN (" . implode(',', $placeholders) . ")";
        }
    }

    if (is_array($risk_team)) {
        $risk_team = array_values(array_filter($risk_team, function ($s) {
            return $s !== 'all' && $s !== '' && $s !== null;
        }));
        if (!empty($risk_team)) {
            $placeholders = [];
            foreach ($risk_team as $i => $val) {
                $ph = ":team_{$i}";
                $placeholders[] = $ph;
                $params[$ph] = (int)$val;
            }
            $sql .= " AND rtt.team_id IN (" . implode(',', $placeholders) . ")";
        }
    }

    if (is_array($risk_owner)) {
        $risk_owner = array_values(array_filter($risk_owner, function ($s) {
            return $s !== 'all' && $s !== '' && $s !== null;
        }));
        if (!empty($risk_owner)) {
            $placeholders = [];
            foreach ($risk_owner as $i => $val) {
                $ph = ":owner_{$i}";
                $placeholders[] = $ph;
                $params[$ph] = (int)$val;
            }
            $sql .= " AND r.owner IN (" . implode(',', $placeholders) . ")";
        }
    }

    if ($current_score_min !== '' && $current_score_min !== null) {
        $sql .= " AND rs.current_risk >= :current_score_min";
        $params[':current_score_min'] = (float)$current_score_min;
    }

    if ($current_score_max !== '' && $current_score_max !== null) {
        $sql .= " AND rs.current_risk <= :current_score_max";
        $params[':current_score_max'] = (float)$current_score_max;
    }

    $sql .= " GROUP BY r.id ORDER BY r.id DESC";

    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    db_close($db);

    return $rows;
}
 
/************************************
 * FUNCTION: GET FRAMEWORK CONTROLS *
 ************************************/
function get_framework_controls($control_ids=false)
{
    if (!function_exists('ce_control_graph_get_framework_controls')) {
        require_once realpath(__DIR__ . '/ce_control_graph_cache.php');
    }
    if (ce_control_graph_enabled()) {
        return ce_control_graph_get_framework_controls($control_ids);
    }

    return get_framework_controls_compute($control_ids);
}

/**
 * All organization controls from framework_controls.
 * Same dataset as governance/index.php and governance/import_controls.php.
 *
 * Named distinctly from control_library.php::get_all_controls() (static CE seed catalog).
 *
 * @param string $search Optional text filter (short_name, long_name, control_number, …)
 * @param string|array $control_status 'all' or array of status ints (1=active, 0=inactive)
 * @return array<int, array<string, mixed>>
 */
function get_all_organization_controls($search = '', $control_status = 'all')
{
    return get_framework_controls_by_filter(
        'all',
        'all',
        'all',
        'all',
        'all',
        'all',
        'all',
        $control_status,
        (string) $search
    );
}

/**
 * Sanitize posted framework_controls primary-key IDs.
 *
 * @param mixed $raw
 * @return array<int, int>
 */
function organization_controls_sanitize_ids($raw): array
{
    $ids = [];
    foreach ((array) $raw as $id) {
        if (ctype_digit((string) $id) && (int) $id > 0) {
            $ids[] = (int) $id;
        }
    }

    return array_values(array_unique($ids));
}

/**
 * Framework control IDs currently linked to mitigations.
 *
 * @param array<int, int> $ids
 * @return array<int, int>
 */
function organization_controls_ids_in_use(array $ids): array
{
    $ids = organization_controls_sanitize_ids($ids);
    if ($ids === [] || !function_exists('table_exists') || !table_exists('mitigation_to_controls')) {
        return [];
    }

    $db = db_open();
    $placeholders = [];
    $params = [];
    foreach ($ids as $i => $id) {
        $key = ':id_' . $i;
        $placeholders[] = $key;
        $params[$key] = $id;
    }
    $stmt = $db->prepare(
        'SELECT DISTINCT control_id FROM mitigation_to_controls WHERE control_id IN (' . implode(', ', $placeholders) . ')'
    );
    $stmt->execute($params);
    $in_use = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    // GOV-CM-04: Also mark controls referenced by cm_control_implementations or live risk_control_effectiveness as in-use
    if (table_exists('cm_control_implementations')) {
        $stmtCm = $db->prepare(
            'SELECT DISTINCT framework_control_id FROM cm_control_implementations WHERE framework_control_id IN (' . implode(', ', $placeholders) . ')'
        );
        $stmtCm->execute($params);
        $in_use = array_merge($in_use, array_map('intval', $stmtCm->fetchAll(PDO::FETCH_COLUMN)));
    }
    if (table_exists('risk_control_effectiveness')) {
        $stmtRce = $db->prepare(
            'SELECT DISTINCT rce.control_id FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id WHERE rce.control_id IN (' . implode(', ', $placeholders) . ')'
        );
        $stmtRce->execute($params);
        $in_use = array_merge($in_use, array_map('intval', $stmtRce->fetchAll(PDO::FETCH_COLUMN)));
    }

    db_close($db);

    return array_values(array_unique($in_use));
}

/**
 * Bulk soft-delete organization framework controls (sets deleted=1 via delete_framework_control).
 *
 * @param array<int, int> $ids
 * @return array{deleted:int, in_use:array<int, int>}
 */
function organization_controls_bulk_delete(array $ids): array
{
    $ids = organization_controls_sanitize_ids($ids);
    $result = ['deleted' => 0, 'in_use' => []];
    if ($ids === []) {
        return $result;
    }

    $in_use = organization_controls_ids_in_use($ids);
    $result['in_use'] = $in_use;
    $eligible = array_values(array_diff($ids, $in_use));

    foreach ($eligible as $id) {
        if (delete_framework_control($id)) {
            $result['deleted']++;
        } else {
            $result['in_use'][] = $id;
        }
    }
    $result['in_use'] = array_values(array_unique($result['in_use']));

    return $result;
}

/**
 * @param mixed $control_ids
 * @return array<int, array<string, mixed>>
 */
function get_framework_controls_compute($control_ids=false)
{
    // Open the database connection
    $db = db_open();
    $sql = "
        SELECT t1.*, t2.name control_class_name, t3.name control_priority_name, t4.name family_short_name, t5.name control_phase_name, t6.name control_owner_name, IFNULL(GROUP_CONCAT(DISTINCT t7.name), '') framework_names, IFNULL(GROUP_CONCAT(DISTINCT t7.value), '') framework_ids, group_concat(distinct ctype.value) control_type_ids
        FROM `framework_controls` t1 
            LEFT JOIN `control_class` t2 on t1.control_class=t2.value
            LEFT JOIN `control_priority` t3 on t1.control_priority=t3.value
            LEFT JOIN `family` t4 on t1.family=t4.value
            LEFT JOIN `control_phase` t5 on t1.control_phase=t5.value
            LEFT JOIN `user` t6 on t1.control_owner=t6.value
            LEFT JOIN `framework_control_mappings` m ON t1.id=m.control_id
            LEFT JOIN `frameworks` t7 ON m.framework=t7.value AND t7.status=1
            LEFT JOIN `framework_control_type_mappings` t8 on t1.id=t8.control_id
            LEFT JOIN `control_type` ctype on ctype.value=t8.control_type_id
        WHERE
            t1.deleted=0
    ";

    if($control_ids !== false) {
        // Sanitizing input
        $control_ids_arr = [];
        foreach(explode(',',$control_ids) as $control_id)
            if (ctype_digit($control_id))
                $control_ids_arr[] = $control_id;

        $sql .= " AND FIND_IN_SET(t1.id, '" . implode(',',$control_ids_arr) . "') ";
    }

    $sql .= " GROUP BY t1.id; ";
    $stmt = $db->prepare($sql);
    $stmt->execute();

    // Get the list in the array
    $controls = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($control_ids !== false && $control_ids !== '') {
        $order = [];
        foreach (explode(',', (string) $control_ids) as $control_id) {
            $control_id = (int) $control_id;
            if ($control_id > 0 && !in_array($control_id, $order, true)) {
                $order[] = $control_id;
            }
        }
        if ($order !== []) {
            $by_id = [];
            foreach ($controls as $control) {
                $by_id[(int) $control['id']] = $control;
            }
            $controls = [];
            foreach ($order as $control_id) {
                if (isset($by_id[$control_id])) {
                    $controls[] = $by_id[$control_id];
                    unset($by_id[$control_id]);
                }
            }
            foreach ($by_id as $control) {
                $controls[] = $control;
            }
        }
    }

    // To speed up, use control names if control_ids param is not empty
    if($control_ids !== false)
    {
        foreach ($controls as $key => &$control)
        {
            $framework_names_arr = explode(",", $control['framework_names']);
            $control['framework_names'] = array();
            foreach($framework_names_arr as $framework_name){
                if($framework_name){
                    $control['framework_names'][] = try_decrypt($framework_name);
                }
            }
            $control['framework_names'] = implode(", ", $control['framework_names']);
        }
    }
    else
    {
        $frameworks = get_frameworks(1);
        foreach ($controls as $key => &$control)
        {
            // Get framework names from framework Ids string
            $framework_ids_arr = explode(",", $control['framework_ids']);
            $control['framework_names'] = array();
            foreach($framework_ids_arr as $framework_id){
                foreach($frameworks as $framework){
                    if($framework_id == $framework['value'])
                    {
                        $control['framework_names'][] = $framework['name'];
                        break;
                    }
                }
            }
            $control['framework_names'] = implode(", ", $control['framework_names']);


        }
    }

    // Close the database connection
    db_close($db);

    return $controls;
}

/**********************************************
 * FUNCTION: GET FRAMEWORK CONTROLS BY FILTER *
 **********************************************/
function get_framework_controls_by_filter($control_class="all", $control_phase="all", $control_owner="all", $control_family="all", $control_framework="all", $control_priority="all", $control_type="all", $control_status="all", $control_text="", $control_ids = "all")
{
    // Open the database connection
    $db = db_open();
    $scopeClause = governance_legacy_scope_clause($db, null, 't1');
    $sql = "
        SELECT t1.*, GROUP_CONCAT(DISTINCT f.value) framework_ids, GROUP_CONCAT(DISTINCT f.name) framework_names, t2.name control_class_name, t3.name control_phase_name, t4.name control_priority_name, t5.name family_short_name, t6.name control_owner_name, t7.name control_maturity_name, t8.name desired_maturity_name, group_concat(distinct ctype.value) control_type_ids, GROUP_CONCAT(DISTINCT m.reference_name) reference_name
        FROM `framework_controls` t1{$scopeClause['join']}
            LEFT JOIN `framework_control_mappings` m on t1.id=m.control_id
            LEFT JOIN `frameworks` f on m.framework=f.value AND f.status=1
            LEFT JOIN `control_class` t2 on t1.control_class=t2.value
            LEFT JOIN `control_phase` t3 on t1.control_phase=t3.value
            LEFT JOIN `control_priority` t4 on t1.control_priority=t4.value
            LEFT JOIN `family` t5 on t1.family=t5.value
            LEFT JOIN `user` t6 on t1.control_owner=t6.value
            LEFT JOIN `control_maturity` t7 on t1.control_maturity=t7.value
            LEFT JOIN `control_maturity` t8 on t1.desired_maturity=t8.value
            LEFT JOIN `framework_control_type_mappings` t9 on t1.id=t9.control_id
            LEFT JOIN `control_type` ctype on ctype.value=t9.control_type_id
        WHERE t1.deleted=0
          AND COALESCE(t1.control_origin, '') <> 'cm_bridge'{$scopeClause['where']}
    ";
    
    // If control class ID is requested.
    if($control_class && is_array($control_class)){
        $where = [0];
        $where_ids = [];
        foreach($control_class as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "(t2.value is NULL OR t2.value='')";
                }
                else
                {
                    $where_ids[] = $val;
                }
            }
        }
        $where[] = "FIND_IN_SET(t2.value, '".implode(",", $where_ids)."')";
        
        $sql .= " AND (". implode(" OR ", $where) . ")";
    }
    elseif($control_class == "all"){
        $sql .= " AND 1 ";
    }
    else{
        $sql .= " AND 0 ";
    }
    
    // If control phase ID is requested.
    if($control_phase && is_array($control_phase)){
        $where = [0];
        $where_ids = [];
        foreach($control_phase as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "(t3.value is NULL OR t3.value='')";
                }
                else
                {
                    $where_ids[] = $val;
                }
            }
        }
        $where[] = "FIND_IN_SET(t3.value, '".implode(",", $where_ids)."')";
        $sql .= " AND (". implode(" OR ", $where) . ")";
    }
    elseif($control_phase == "all"){
        $sql .= " AND 1 ";
    }
    else{
        $sql .= " AND 0 ";
    }
    
    // If control priority ID is requested.
    if($control_priority && is_array($control_priority)){
        $where = [0];
        $where_ids = [];
        foreach($control_priority as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "(t4.value is NULL OR t4.value='')";
                }
                else
                {
                    $where_ids[] = $val;
                }
            }
        }
        $where[] = "FIND_IN_SET(t4.value, '".implode(",", $where_ids)."')";
        $sql .= " AND (". implode(" OR ", $where) . ")";
    }
    elseif($control_priority == "all"){
        $sql .= " AND 1 ";
    }
    else{
        $sql .= " AND 0 ";
    }

    // If control family ID is requested.
    if($control_family && is_array($control_family)){
        $where = [0];
        $where_ids = [];
        foreach($control_family as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "(t5.value is NULL OR t5.value='')";
                }
                else
                {
                    $where_ids[] = $val;
                }
            }
        }

        if (!empty($where_ids)) {
            $where[] = "t5.value IN (".implode(",", $where_ids).")";
        }

        $sql .= " AND (". implode(" OR ", $where) . ")";
    }
    elseif($control_family == "all"){
        $sql .= " AND 1 ";
    }
    else{
        $sql .= " AND 0 ";
    }
    
    // If control owner ID is requested.
    if($control_owner && is_array($control_owner)){
        $where = [0];
        $where_or_ids = [];
        foreach($control_owner as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "(t6.value is NULL OR t6.value='')";
                }
                else
                {
                    $where_or_ids[] = $val;
                }
            }
        }

        if (!empty($where_or_ids)) {
            $where[] = "FIND_IN_SET(t6.value, '".implode(",", $where_or_ids)."')";
        }

        $sql .= " AND (". implode(" OR ", $where) . ")";
    }
    elseif($control_owner == "all"){
        $sql .= " AND 1 ";
    }
    else{
        $sql .= " AND 0 ";
    }
    
    // If control framework ID is requested.
    if($control_framework && is_array($control_framework)){
        $where = [0];
        $where_or_ids = [];
        foreach($control_framework as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "m.control_id is NULL";
                }
                else
                {
                    $where_or_ids[] = $val;
                }
            }
        }
        if (!empty($where_or_ids)) {
            $where[] = "EXISTS (SELECT 1 FROM `framework_control_mappings` mf WHERE mf.control_id = t1.id AND mf.framework IN (".implode(",", $where_or_ids)."))";
        }
        
        $sql .= " AND (". implode(" OR ", $where) . ")";

    }
    elseif($control_framework == "all"){
        $sql .= " AND 1 ";
    }
    else{
        $sql .= " AND 0 ";
    }

    // If control type ID is requested.
    if($control_type && is_array($control_type)){
        $where = [0];
        $where_or_ids = [];
        foreach($control_type as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "ctype.value is NULL";
                }
                else
                {
                    $where_or_ids[] = $val;
                }
            }
        }
        $where[] = "FIND_IN_SET(ctype.value, '".implode(",", $where_or_ids)."')";
        
        $sql .= " AND (". implode(" OR ", $where) . ")";

    }
    elseif($control_type == "all"){
        $sql .= " AND 1 ";
    }
    else{
        $sql .= " AND 0 ";
    }

    // If control status is requested.
    if($control_status && is_array($control_status)){
        $where = [0];
        $where_or_ids = [];
        foreach($control_status as $val){
            $val = (int)$val;
            $where_or_ids[] = $val;
        }
        $where[] = "FIND_IN_SET(t1.control_status, '".implode(",", $where_or_ids)."')";

        $sql .= " AND (". implode(" OR ", $where) . ")";

    }
    elseif($control_status == "all"){
        $sql .= " AND 1 ";
    }
    else{
        $sql .= " AND 0 ";
    }

    // If control ID is requested.
    if($control_ids && is_array($control_ids)){
        $where = [0];
        $where_or_ids = [];
        foreach($control_ids as $val){
            $val = (int)$val;
            if($val)
            {
                $where_or_ids[] = $val;
            }
        }
        $where[] = "FIND_IN_SET(t1.id, '".implode(",", $where_or_ids)."')";
        
        $sql .= " AND (". implode(" OR ", $where) . ")";

    }
    elseif($control_ids == "all"){
        $sql .= " AND 1 ";
    }
    else{
        $sql .= " AND 0 ";
    }

    $sql .= " GROUP BY t1.id ORDER BY t1.id; ";

    $stmt = $db->prepare($sql);

    $stmt->execute();
    // Controls by filter except framework
    $controls = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Final results
    $filtered_controls = array();
    
    $frameworks = get_frameworks(1);

    foreach ($controls as $key => $control)
    {
        // Get framework names from framework Ids string
        $framework_ids = explode(",", (string)$control['framework_ids']);
        
        $decrypted_framework_names = [];
        foreach($framework_ids as $framework_id)
        {
            if(!empty($frameworks[$framework_id]['name'])){
                $decrypted_framework_names[] = $frameworks[$framework_id]['name'];
            }
        }
        
        $control['framework_names'] = implode(", ", $decrypted_framework_names);

        // Filter by search text
        if(
            !$control_text 
            || (stripos((string)$control['short_name'], $control_text) !== false) 
            || (stripos((string)$control['long_name'], $control_text) !== false) 
            || (stripos((string)$control['description'], $control_text) !== false) 
            || (stripos((string)$control['supplemental_guidance'], $control_text) !== false) 
            || (stripos((string)$control['control_number'], $control_text) !== false)
            || (stripos((string)$control['control_class_name'], $control_text) !== false) 
            || (stripos((string)$control['control_phase_name'], $control_text) !== false) 
            || (stripos((string)$control['control_priority_name'], $control_text) !== false) 
            || (stripos((string)$control['family_short_name'], $control_text) !== false) 
            || (stripos((string)$control['control_owner_name'], $control_text) !== false) 
            || (stripos((string)$control['framework_names'], $control_text) !== false)
            || (stripos((string)$control['reference_name'], $control_text) !== false)
        )
        {
            $filtered_controls[] = $control;
        }

    }

    // Close the database connection
    db_close($db);

    return $filtered_controls;
}

/**
 * OPT-03: Genuine server-side paginated query for Legacy / Imported Controls (Details & Manage).
 *
 * Uses bounded LIMIT/OFFSET (max 100), SQL-level lifecycle draft exclusion, prepared bindings,
 * whitelisted ORDER BY with stable id tie-breaker, and 2-phase ID hydration + column pruning.
 *
 * @param array<string, mixed> $filters
 * @param array<string, mixed> $options ['mode' => 'detail'|'list', 'start' => int, 'length' => int, 'order_col' => int, 'order_dir' => string]
 * @return array{rows: array<int, array<string, mixed>>, recordsFiltered: int, limit: int, offset: int}
 */
function get_framework_controls_paginated(array $filters, array $options = []): array
{
    $mode = (($options['mode'] ?? 'detail') === 'list') ? 'list' : 'detail';
    $defaultLimit = ($mode === 'list') ? 25 : 10;
    $maxLimit = 100;

    $offset = max(0, (int) ($options['start'] ?? 0));
    $rawLength = isset($options['length']) ? (int) $options['length'] : $defaultLimit;
    if ($rawLength === -1 || $rawLength > $maxLimit) {
        $limit = $maxLimit;
    } elseif ($rawLength <= 0) {
        $limit = $defaultLimit;
    } else {
        $limit = $rawLength;
    }

    $control_class = $filters['control_class'] ?? 'all';
    $control_phase = $filters['control_phase'] ?? 'all';
    $control_owner = $filters['control_owner'] ?? 'all';
    $control_family = $filters['control_family'] ?? 'all';
    $control_framework = $filters['control_framework'] ?? 'all';
    $control_priority = $filters['control_priority'] ?? 'all';
    $control_type = $filters['control_type'] ?? 'all';
    $control_status = $filters['control_status'] ?? 'all';
    $control_text = trim((string) ($filters['control_text'] ?? ''));
    $control_name = trim((string) ($filters['control_name'] ?? ''));
    $control_origin = trim((string) ($filters['control_origin'] ?? ''));

    $db = db_open();
    $scopeClause = governance_legacy_scope_clause($db, null, 't1');

    $joins = [];
    $whereParts = [
        "t1.deleted = 0",
        "COALESCE(t1.control_origin, '') <> 'cm_bridge'",
    ];
    if ($scopeClause['where'] !== '') {
        $whereParts[] = ltrim(trim($scopeClause['where']), 'AND ');
    }
    $params = [];

    if (!function_exists('control_lifecycle_schema_ready')) {
        require_once realpath(__DIR__ . '/control_lifecycle.php');
    }
    if (function_exists('control_lifecycle_schema_ready') && control_lifecycle_schema_ready()) {
        $whereParts[] = "COALESCE(t1.lifecycle_status, 'active') <> 'draft'";
    }

    // Helper for simple FK column filters (supports -1 for unassigned/NULL/0)
    $addSimpleFilter = static function ($filterVal, string $colExpr, string $joinKey = '', string $joinSql = '') use (&$whereParts, &$joins): void {
        if ($filterVal === 'all') {
            return;
        }
        if (!is_array($filterVal) || count($filterVal) === 0) {
            $whereParts[] = '0 = 1';
            return;
        }
        $hasUnassigned = false;
        $ids = [];
        foreach ($filterVal as $v) {
            $iv = (int) $v;
            if ($iv === -1) {
                $hasUnassigned = true;
            } elseif ($iv > 0) {
                $ids[$iv] = $iv;
            }
        }
        if ($joinKey !== '' && $joinSql !== '') {
            $joins[$joinKey] = $joinSql;
        }
        $or = [];
        if ($hasUnassigned) {
            $or[] = "({$colExpr} IS NULL OR {$colExpr} = 0)";
        }
        if (!empty($ids)) {
            $or[] = "{$colExpr} IN (" . implode(',', array_values($ids)) . ")";
        }
        $whereParts[] = empty($or) ? '0 = 1' : '(' . implode(' OR ', $or) . ')';
    };

    $addSimpleFilter($control_class, 't2.value', 't2', "LEFT JOIN `control_class` t2 ON t1.control_class = t2.value");
    $addSimpleFilter($control_phase, 't3.value', 't3', "LEFT JOIN `control_phase` t3 ON t1.control_phase = t3.value");
    $addSimpleFilter($control_priority, 't4.value', 't4', "LEFT JOIN `control_priority` t4 ON t1.control_priority = t4.value");
    $addSimpleFilter($control_family, 't5.value', 't5', "LEFT JOIN `family` t5 ON t1.family = t5.value");
    $addSimpleFilter($control_owner, 't6.value', 't6', "LEFT JOIN `user` t6 ON t1.control_owner = t6.value");

    // Control framework filter (EXISTS / NOT EXISTS avoids join row multiplication)
    if ($control_framework !== 'all') {
        if (!is_array($control_framework) || count($control_framework) === 0) {
            $whereParts[] = '0 = 1';
        } else {
            $hasUnassigned = false;
            $fwIds = [];
            foreach ($control_framework as $v) {
                $iv = (int) $v;
                if ($iv === -1) {
                    $hasUnassigned = true;
                } elseif ($iv > 0) {
                    $fwIds[$iv] = $iv;
                }
            }
            $or = [];
            if ($hasUnassigned) {
                $or[] = "NOT EXISTS (SELECT 1 FROM `framework_control_mappings` mf_u WHERE mf_u.control_id = t1.id)";
            }
            if (!empty($fwIds)) {
                $or[] = "EXISTS (SELECT 1 FROM `framework_control_mappings` mf_i WHERE mf_i.control_id = t1.id AND mf_i.framework IN (" . implode(',', array_values($fwIds)) . "))";
            }
            $whereParts[] = empty($or) ? '0 = 1' : '(' . implode(' OR ', $or) . ')';
        }
    }

    // Control type filter (skip if -1 + all control_type IDs are selected, which matches 100% of rows)
    if ($control_type !== 'all') {
        if (!is_array($control_type) || count($control_type) === 0) {
            $whereParts[] = '0 = 1';
        } else {
            $hasUnassigned = false;
            $typeIds = [];
            foreach ($control_type as $v) {
                $iv = (int) $v;
                if ($iv === -1) {
                    $hasUnassigned = true;
                } elseif ($iv > 0) {
                    $typeIds[$iv] = $iv;
                }
            }
            $allTypeIds = $db->query("SELECT value FROM `control_type`")->fetchAll(PDO::FETCH_COLUMN);
            $allTypeInts = array_map('intval', $allTypeIds ?: []);
            $coversAllTypes = $hasUnassigned && count(array_diff($allTypeInts, array_values($typeIds))) === 0;
            if (!$coversAllTypes) {
                $or = [];
                if ($hasUnassigned) {
                    $or[] = "NOT EXISTS (SELECT 1 FROM `framework_control_type_mappings` fctm_u INNER JOIN `control_type` ct_u ON ct_u.value = fctm_u.control_type_id WHERE fctm_u.control_id = t1.id)";
                }
                if (!empty($typeIds)) {
                    $or[] = "EXISTS (SELECT 1 FROM `framework_control_type_mappings` fctm_i WHERE fctm_i.control_id = t1.id AND fctm_i.control_type_id IN (" . implode(',', array_values($typeIds)) . "))";
                }
                $whereParts[] = empty($or) ? '0 = 1' : '(' . implode(' OR ', $or) . ')';
            }
        }
    }

    // Control status filter
    if ($control_status !== 'all') {
        if (!is_array($control_status) || count($control_status) === 0) {
            $whereParts[] = '0 = 1';
        } else {
            $statusInts = [];
            foreach ($control_status as $v) {
                $statusInts[(int) $v] = (int) $v;
            }
            if (!(isset($statusInts[0]) && isset($statusInts[1]))) {
                $whereParts[] = "t1.control_status IN (" . implode(',', array_values($statusInts)) . ")";
            }
        }
    }

    // Manage control_origin filter
    if ($control_origin === 'cm_import_v2') {
        $whereParts[] = "t1.control_origin = 'cm_import_v2'";
    } elseif ($control_origin === 'legacy') {
        $whereParts[] = "(t1.control_origin IS NULL OR t1.control_origin = '')";
    }

    // Manage control_name filter (matches name, code, or exact ID)
    if ($control_name !== '') {
        $whereParts[] = "(t1.short_name LIKE :control_name_s OR t1.long_name LIKE :control_name_l OR t1.control_number LIKE :control_name_c OR CAST(t1.id AS CHAR) = :control_name_id)";
        $params[':control_name_s'] = '%' . $control_name . '%';
        $params[':control_name_l'] = '%' . $control_name . '%';
        $params[':control_name_c'] = '%' . $control_name . '%';
        $params[':control_name_id'] = $control_name;
    }

    // Full-text control_text search (includes lookup names + decrypted framework names)
    if ($control_text !== '') {
        $joins['t2'] = "LEFT JOIN `control_class` t2 ON t1.control_class = t2.value";
        $joins['t3'] = "LEFT JOIN `control_phase` t3 ON t1.control_phase = t3.value";
        $joins['t4'] = "LEFT JOIN `control_priority` t4 ON t1.control_priority = t4.value";
        $joins['t5'] = "LEFT JOIN `family` t5 ON t1.family = t5.value";
        $joins['t6'] = "LEFT JOIN `user` t6 ON t1.control_owner = t6.value";

        $like = '%' . $control_text . '%';
        $textOr = [
            "t1.short_name LIKE :q_sn",
            "t1.long_name LIKE :q_ln",
            "t1.description LIKE :q_desc",
            "t1.supplemental_guidance LIKE :q_sg",
            "t1.control_number LIKE :q_cn",
            "t2.name LIKE :q_c2",
            "t3.name LIKE :q_c3",
            "t4.name LIKE :q_c4",
            "t5.name LIKE :q_c5",
            "t6.name LIKE :q_c6",
            "EXISTS (SELECT 1 FROM `framework_control_mappings` mf_q WHERE mf_q.control_id = t1.id AND mf_q.reference_name LIKE :q_ref)",
        ];
        $params[':q_sn'] = $like;
        $params[':q_ln'] = $like;
        $params[':q_desc'] = $like;
        $params[':q_sg'] = $like;
        $params[':q_cn'] = $like;
        $params[':q_c2'] = $like;
        $params[':q_c3'] = $like;
        $params[':q_c4'] = $like;
        $params[':q_c5'] = $like;
        $params[':q_c6'] = $like;
        $params[':q_ref'] = $like;

        $frameworks = get_frameworks(1);
        $matchingFwIds = [];
        foreach ($frameworks as $fwId => $fwRow) {
            if (!empty($fwRow['name']) && stripos((string) $fwRow['name'], $control_text) !== false) {
                $matchingFwIds[] = (int) $fwId;
            }
        }
        if (!empty($matchingFwIds)) {
            $textOr[] = "EXISTS (SELECT 1 FROM `framework_control_mappings` mf_fw WHERE mf_fw.control_id = t1.id AND mf_fw.framework IN (" . implode(',', $matchingFwIds) . "))";
        }
        $whereParts[] = '(' . implode(' OR ', $textOr) . ')';
    }

    // Whitelisted ORDER BY with stable id tie-breaker
    $orderDir = strtolower((string) ($options['order_dir'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
    $orderCol = isset($options['order_col']) ? (int) $options['order_col'] : -1;
    $orderBy = ($mode === 'list') ? 't1.id DESC' : 't1.id ASC';
    if ($mode === 'list') {
        $sortMap = [
            1 => ['expr' => 't1.id', 'join' => ''],
            2 => ['expr' => 't1.short_name', 'join' => ''],
            3 => ['expr' => 'COALESCE(t1.de_l, t1.ce_design_percent, 0)', 'join' => ''],
            4 => ['expr' => 't6.name', 'join' => 't6'],
            5 => ['expr' => 't1.control_status', 'join' => ''],
        ];
        if (isset($sortMap[$orderCol])) {
            if ($sortMap[$orderCol]['join'] === 't6') {
                $joins['t6'] = "LEFT JOIN `user` t6 ON t1.control_owner = t6.value";
            } elseif ($sortMap[$orderCol]['join'] === 't2') {
                $joins['t2'] = "LEFT JOIN `control_class` t2 ON t1.control_class = t2.value";
            }
            $orderBy = $sortMap[$orderCol]['expr'] . ' ' . $orderDir . ', t1.id ASC';
        }
    }

    $fromAndWhere = " FROM `framework_controls` t1{$scopeClause['join']} " . implode(' ', array_values($joins)) . " WHERE " . implode(' AND ', $whereParts);

    // Step 1: Exact filtered count
    $countStmt = $db->prepare("SELECT COUNT(1) {$fromAndWhere}");
    foreach ($params as $k => $v) {
        $countStmt->bindValue($k, $v, PDO::PARAM_STR);
    }
    $countStmt->execute();
    $recordsFiltered = (int) $countStmt->fetchColumn();

    if ($recordsFiltered === 0 || $offset >= $recordsFiltered) {
        db_close($db);
        return ['rows' => [], 'recordsFiltered' => $recordsFiltered, 'limit' => $limit, 'offset' => $offset];
    }

    // Step 2: Fetch ONLY the requested page IDs (bounded LIMIT/OFFSET)
    $idStmt = $db->prepare("SELECT t1.id {$fromAndWhere} ORDER BY {$orderBy} LIMIT :pg_limit OFFSET :pg_offset");
    foreach ($params as $k => $v) {
        $idStmt->bindValue($k, $v, PDO::PARAM_STR);
    }
    $idStmt->bindValue(':pg_limit', $limit, PDO::PARAM_INT);
    $idStmt->bindValue(':pg_offset', $offset, PDO::PARAM_INT);
    $idStmt->execute();
    $pageIds = array_map('intval', $idStmt->fetchAll(PDO::FETCH_COLUMN));

    if (empty($pageIds)) {
        db_close($db);
        return ['rows' => [], 'recordsFiltered' => $recordsFiltered, 'limit' => $limit, 'offset' => $offset];
    }

    $idListSql = implode(',', $pageIds);

    // Step 3: Hydrate ONLY the page IDs (column-pruned for Manage, full detail for Details)
    if ($mode === 'list') {
        $hydrateSql = "
            SELECT
                t1.id, t1.control_number, t1.short_name, t1.long_name, t1.control_status,
                t1.control_maturity, t1.ce_design_percent, t1.de_l, t1.de_i,
                t1.lifecycle_status, t1.control_origin,
                t2.name AS control_class_name,
                t6.name AS control_owner_name
            FROM `framework_controls` t1
                LEFT JOIN `control_class` t2 ON t1.control_class = t2.value
                LEFT JOIN `user` t6 ON t1.control_owner = t6.value
            WHERE t1.id IN ({$idListSql})
            ORDER BY FIELD(t1.id, {$idListSql})
        ";
        $rows = $db->query($hydrateSql)->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $hydrateSql = "
            SELECT
                t1.*,
                GROUP_CONCAT(DISTINCT f.value) AS framework_ids,
                GROUP_CONCAT(DISTINCT f.name) AS framework_names,
                t2.name AS control_class_name,
                t3.name AS control_phase_name,
                t4.name AS control_priority_name,
                t5.name AS family_short_name,
                t6.name AS control_owner_name,
                t7.name AS control_maturity_name,
                t8.name AS desired_maturity_name,
                GROUP_CONCAT(DISTINCT ctype.value) AS control_type_ids,
                GROUP_CONCAT(DISTINCT m.reference_name) AS reference_name
            FROM `framework_controls` t1
                LEFT JOIN `framework_control_mappings` m ON t1.id = m.control_id
                LEFT JOIN `frameworks` f ON m.framework = f.value AND f.status = 1
                LEFT JOIN `control_class` t2 ON t1.control_class = t2.value
                LEFT JOIN `control_phase` t3 ON t1.control_phase = t3.value
                LEFT JOIN `control_priority` t4 ON t1.control_priority = t4.value
                LEFT JOIN `family` t5 ON t1.family = t5.value
                LEFT JOIN `user` t6 ON t1.control_owner = t6.value
                LEFT JOIN `control_maturity` t7 ON t1.control_maturity = t7.value
                LEFT JOIN `control_maturity` t8 ON t1.desired_maturity = t8.value
                LEFT JOIN `framework_control_type_mappings` t9 ON t1.id = t9.control_id
                LEFT JOIN `control_type` ctype ON ctype.value = t9.control_type_id
            WHERE t1.id IN ({$idListSql})
            GROUP BY t1.id
            ORDER BY FIELD(t1.id, {$idListSql})
        ";
        $rows = $db->query($hydrateSql)->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($rows)) {
            $frameworks = get_frameworks(1);
            foreach ($rows as &$control) {
                $framework_ids = explode(',', (string) ($control['framework_ids'] ?? ''));
                $decrypted_framework_names = [];
                foreach ($framework_ids as $framework_id) {
                    if (!empty($frameworks[$framework_id]['name'])) {
                        $decrypted_framework_names[] = $frameworks[$framework_id]['name'];
                    }
                }
                $control['framework_names'] = implode(', ', $decrypted_framework_names);
            }
            unset($control);
        }
    }

    db_close($db);

    return [
        'rows' => $rows,
        'recordsFiltered' => $recordsFiltered,
        'limit' => $limit,
        'offset' => $offset,
    ];
}

/************************************
 * FUNCTION: ADD NEW FRAMEWORK      *
 ************************************/
function add_framework($name, $description, $parent=0, $status=1){
    // Open the database connection
    $db = db_open();
    
    // Get latest order
    $stmt = $db->prepare("SELECT max(`order`) as `maxOrder` FROM `frameworks` where status=:status");
    $stmt->bindParam(":status", $status);
    $stmt->execute();
    $row = $stmt->fetch();
    if(isset($row[0])){
        $order = $row[0] + 1;
    }else{
        $order = 0;
    }
    
    // Sanitizing input that comes from the WYSIWYG editor or outside sources
    $description = purify_html($description);

    $try_encrypt_name = try_encrypt($name);
    $try_encrypt_descryption = try_encrypt($description);

    // Check if the framework exists
    $stmt = $db->prepare("SELECT * FROM `frameworks` where name=:name");
    $stmt->bindParam(":name", $try_encrypt_name);
    $stmt->execute();
    $row = $stmt->fetch();
    if(isset($row[0])){
        return false;
    }

    // Create a framework
    $stmt = $db->prepare("INSERT INTO `frameworks` (`name`, `description`, `parent`, `status`, `order`) VALUES (:name, :description, :parent, :status, :order)");
    $stmt->bindParam(":name", $try_encrypt_name, PDO::PARAM_STR, 100);
    $stmt->bindParam(":description", $try_encrypt_descryption, PDO::PARAM_STR, 1000);
    $stmt->bindParam(":parent", $parent, PDO::PARAM_INT);
    $stmt->bindParam(":status", $status, PDO::PARAM_INT);
    $stmt->bindParam(":order", $order, PDO::PARAM_INT);
    $stmt->execute();
    
    $framework_id = $db->lastInsertId();

    // If customization extra is enabled
    if(customization_extra())
    {
        // Include the extra
        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

        // If there is error in saving custom asset values, return false
        if(save_custom_field_values($framework_id, "framework") != true)
        {
            delete_frameworks($framework_id);
            return false;
        }
    }

    $message = "A new framework named \"{$name}\" was created by username \"" . $_SESSION['user'] . "\".";
    write_log((int)$framework_id + 1000, $_SESSION['uid'], $message, "framework");
    
    // Close the database connection
    db_close($db);

    return $framework_id;
}


/********************************************************************************
 * FUNCTION: DETECT CIRCULAR PARENT REFERENCE                                   *
 * Detecting whether with the new parent there would be a circular reference.   *
 * Circular reference in this case means that a going up in the                 *
 * list of parents we'd eventually find the framework we started from.          *
 * Returns true if there'd be a circular reference, false otherwise.            *
 ********************************************************************************/
function detect_circular_parent_reference($framework_id, $parent) {

    $db = db_open();

    $ancestor = $parent;
    $result = false;

    // Go through the list of ancestors
    do {
        $stmt = $db->prepare("SELECT `parent` FROM `frameworks` WHERE `value` = :ancestor");
        $stmt->bindParam(":ancestor", $ancestor, PDO::PARAM_INT);
        $stmt->execute();
        $ancestor = (int)$stmt->fetchColumn();

        // Exit when we either found ourself among the ancestors
        if ($ancestor === (int)$framework_id) {
            $result = true;
            break;
        }
    } while ($ancestor); // or reached the root

    db_close($db);

    return $result;
}

/******************************
 * FUNCTION: UPDATE FRAMEWORK *
 ******************************/
function update_framework($framework_id, $name, $description=false, $parent=false){

    global $lang;

    if (isset($name)) {
        $name = trim($name);

        if (!$name) {
            set_alert(true, "bad", $lang['FrameworkNameCantBeEmpty']);
            return false;
        }
    }

    $encrypted_name = try_encrypt($name);

    // Open the database connection
    $db = db_open();

    // Check if the name is already taken by another framework
    $stmt = $db->prepare("SELECT 1 FROM `frameworks` WHERE `name` = :name AND `value` <> :framework_id;");
    $stmt->bindParam(":name", $encrypted_name);
    $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetchColumn();

    if($result) {
        set_alert(true, "bad", $lang['FrameworkNameExist']);
        return false;
    }

    // Check if the user is going to setup a circular reference
    if ($parent && detect_circular_parent_reference($framework_id, $parent)) {
        set_alert(true, "bad", $lang['FrameworkCantBeItsOwnParent']); //No you don't! Circular reference detected...
        return false;
    }

    // If customization extra is enabled
    if(customization_extra())
    {
        // Include the extra
        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

        if (!save_custom_field_values($framework_id, "framework")) {
            return false;
        }
    }

    $framework = get_framework($framework_id);

    $framework['name'] = $encrypted_name;
    // Sanitizing input that comes from the WYSIWYG editor or outside sources
    $framework['description'] = $description === false ? try_encrypt($framework['description']) : try_encrypt(purify_html($description));
    $framework['parent'] = $parent === false ? $framework['parent'] : $parent;

    // Create a framework
    $stmt = $db->prepare("UPDATE `frameworks` SET `name`=:name, `description`=:description, `parent`=:parent WHERE value=:framework_id;");
    $stmt->bindParam(":name", $framework['name'], PDO::PARAM_STR, 100);
    $stmt->bindParam(":description", $framework['description'], PDO::PARAM_STR, 1000);
    $stmt->bindParam(":parent", $framework['parent'], PDO::PARAM_INT);
    $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
    $stmt->execute();

    $message = "A framework named \"{$name}\" was updated by username \"" . $_SESSION['user'] . "\".";
    write_log((int)$framework_id + 1000, $_SESSION['uid'], $message, "framework");
    
    // Close the database connection
    db_close($db);

    return true;
}

/***********************************************
 * FUNCTION: GET CHILD FRAMEWORKS BY PARENT ID *
 ***********************************************/
function get_child_frameworks($parent_id, $status="all")
{
    // Open the database connection
    $db = db_open();

    $sql = "SELECT t1.* FROM `frameworks` t1 WHERE t1.parent=:parent_id ";
    
    if($status != "all"){
        $sql .= " AND status=:status; ";
    }else{
        $sql .= ";";
    }
    
    $stmt = $db->prepare($sql);
    $stmt->bindParam(":parent_id", $parent_id, PDO::PARAM_INT);
    if($status != "all"){
        $stmt->bindParam(":status", $status, PDO::PARAM_INT);
    }
    $stmt->execute();

    $results = $stmt->fetchAll();
    
    // Close the database connection
    db_close($db);
    
    return $results;
}

/***************************************************
 * FUNCTION: GET ALL CHILD FRAMEWORKS BY PARENT ID *
 ***************************************************/
function get_all_child_frameworks($parent_id, $status=false, $decrypt=true)
{
    $frameworks = get_frameworks($status, $decrypt);
    $child_frameworks = [];
    get_all_childs($frameworks, $parent_id, $child_frameworks, "value");
    
    return $child_frameworks;
}

/********************************************
 * FUNCTION: DELETE FRAMEWORKS BY PARENT ID *
 ********************************************/
function delete_frameworks($framework_id){
    $framework = get_framework($framework_id);
    // Check framework ID is valid
    if($framework)
    {
        $parent = $framework['parent'];
        $name = $framework['name'];
        // Open the database connection
        $db = db_open();

        // Delete framework by ID
        $stmt = $db->prepare("DELETE FROM `frameworks` WHERE value=:value");
        $stmt->bindParam(":value", $framework_id, PDO::PARAM_INT);
        $stmt->execute();
        
        // Update parents for child frameworks
        $frameworks = get_child_frameworks($framework_id);
        foreach($frameworks as $framework){
            $stmt = $db->prepare("UPDATE `frameworks` SET `parent`=:parent WHERE `value` = :framework_id ");
            
            $stmt->bindParam(":parent", $parent, PDO::PARAM_INT);
            $stmt->bindParam(":framework_id", $framework['value'], PDO::PARAM_INT);
            
            // Execute the database query
            $stmt->execute();
        }

        // Close the database connection
        db_close($db);

        // If customization extra is enabled, delete custom_framework_data related with framework ID
        if(customization_extra())
        {
            require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
            delete_custom_data_by_row_id($framework_id, "framework");
        }

        $message = "A framework named \"{$name}\" was deleted by username \"" . $_SESSION['user'] . "\".";
        write_log((int)$framework_id + 1000, $_SESSION['uid'], $message, "framework");

        // Removing residual junction table entries
        cleanup_after_delete("frameworks");

        return true;
    }
    // Check framework ID doesn't exist
    else
    {
        return false;
    }

}

/************************************
 * FUNCTION: UPDATE FRAMEWORK ORDER *
 ************************************/
function update_framework_orders($framework_ids){
    // Open the database connection
    $db = db_open();

    foreach($framework_ids as $key => $framework_id){
        // If this is the team table
        $stmt = $db->prepare("UPDATE `frameworks` SET `order` = :order WHERE `value` = :framework_id ");
        
        $stmt->bindParam(":order", $key, PDO::PARAM_INT);
        $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
        
        // Execute the database query
        $stmt->execute();
    }
    
    // Close the database connection
    db_close($db);
}

/**
 * True when control description has no meaningful text (HTML stripped).
 */
function governance_control_description_is_empty(?string $description): bool
{
    $text = trim(strip_tags(html_entity_decode((string) $description, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    $text = preg_replace('/\s+/u', '', $text) ?? '';

    return $text === '';
}

/**
 * Validate required catalog fields (description, owner). Returns error message or null.
 */
function governance_validate_control_catalog_required(array $control): ?string
{
    global $lang;

    if (governance_control_description_is_empty($control['description'] ?? null)) {
        return $lang['ControlDescriptionRequired'] ?? 'Control Description is required.';
    }
    if ((int) ($control['control_owner'] ?? 0) <= 0) {
        return $lang['ControlOwnerRequired'] ?? 'Control Owner is required.';
    }

    return null;
}

/************************************
 * FUNCTION: ADD NEW FRAMEWORK      *
 ************************************/
function add_framework_control($control){

    global $lang, $escaper;

    // LEG-P2-02: Backend Read-Only Guard at service boundary
    require_once realpath(__DIR__ . '/cm/CmLegacyControlReadOnlyGuard.php');
    $guardDb = db_open();
    try {
        \Cm\CmLegacyControlReadOnlyGuard::assertLegacyMutable($guardDb, null, (int) ($_SESSION['uid'] ?? 0), 'add_framework_control', 'LEGACY_UI');
    } catch (\Cm\CmAuthorizationException $e) {
        db_close($guardDb);
        set_alert(true, 'bad', $e->getMessage());
        return false;
    }
    db_close($guardDb);
    
    $short_name = isset($control['short_name']) ? $control['short_name'] : "";
    $long_name = isset($control['long_name']) ? $control['long_name'] : "";
    $description = isset($control['description']) ? $control['description'] : "";
    $supplemental_guidance = isset($control['supplemental_guidance']) ? $control['supplemental_guidance'] : "";
    $framework_ids = !empty($control['framework_ids']) ? (is_array($control['framework_ids']) ? $control['framework_ids'] : explode(",", $control['framework_ids'])) : [];
    $control_owner = isset($control['control_owner']) ? (int)$control['control_owner'] : 0;
    $required_error = governance_validate_control_catalog_required($control);
    if ($required_error !== null) {
        set_alert(true, 'bad', $required_error);

        return false;
    }
    $control_class = isset($control['control_class']) ? (int)$control['control_class'] : 0;
    $control_phase = isset($control['control_phase']) ? (int)$control['control_phase'] : 0;
    $control_number = isset($control['control_number']) ? $control['control_number'] : "";
    $control_current_maturity = isset($control['control_current_maturity']) ? $control['control_current_maturity'] : get_setting("default_current_maturity");
    $control_desired_maturity = isset($control['control_desired_maturity']) ? $control['control_desired_maturity'] : get_setting("default_desired_maturity");
    $control_priority = isset($control['control_priority']) ? (int)$control['control_priority'] : 0;
    $control_type = isset($control['control_type']) ? $control['control_type'] : [1];
    $control_status = isset($control['control_status']) ? (int)$control['control_status'] : 1;
    $family = isset($control['family']) ? (int)$control['family'] : 0;
    $mitigation_percent = isset($control['mitigation_percent']) ? (int)$control['mitigation_percent'] : 0;

    if (!function_exists('ce_resolve_design_percent_for_control')) {
        require_once realpath(__DIR__ . '/ce_design_operating.php');
    }
    $has_ce_design = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');
    $ce_design_percent = $has_ce_design ? ce_resolve_design_percent_for_control($control) : null;
    
    // Open the database connection
    $db = db_open();

    // Check if the control exists
    $stmt = $db->prepare("SELECT COUNT(*) FROM `framework_controls` where short_name=:short_name");
    $stmt->bindParam(":short_name", $short_name);
    $stmt->execute();
    $count = (int)$stmt->fetchColumn();
    if($count > 0){
        set_alert(true, "bad", $escaper->escapeHtml($lang['TheControlAlreadyExists']));
        return false;
    }

    // Create a framework
    if ($has_ce_design) {
        $stmt = $db->prepare("INSERT INTO `framework_controls` (`short_name`, `long_name`, `description`, `supplemental_guidance`, `control_owner`, `control_class`, `control_phase`, `control_number`, `control_maturity`, `desired_maturity`, `control_priority`, `family`, `mitigation_percent`, `control_status`, `ce_design_percent`) VALUES (:short_name, :long_name, :description, :supplemental_guidance, :control_owner, :control_class, :control_phase, :control_number, :control_current_maturity, :control_desired_maturity, :control_priority, :family, :mitigation_percent, :control_status, :ce_design_percent)");
        $stmt->bindValue(':ce_design_percent', $ce_design_percent);
    } else {
        $stmt = $db->prepare("INSERT INTO `framework_controls` (`short_name`, `long_name`, `description`, `supplemental_guidance`, `control_owner`, `control_class`, `control_phase`, `control_number`, `control_maturity`, `desired_maturity`, `control_priority`, `family`, `mitigation_percent`, `control_status`) VALUES (:short_name, :long_name, :description, :supplemental_guidance, :control_owner, :control_class, :control_phase, :control_number, :control_current_maturity, :control_desired_maturity, :control_priority, :family, :mitigation_percent, :control_status)");
    }
    $stmt->bindParam(":short_name", $short_name, PDO::PARAM_STR, 1000);
    $stmt->bindParam(":long_name", $long_name, PDO::PARAM_STR);
    $stmt->bindParam(":description", $description, PDO::PARAM_STR);
    $stmt->bindParam(":supplemental_guidance", $supplemental_guidance, PDO::PARAM_STR);
    $stmt->bindParam(":control_owner", $control_owner, PDO::PARAM_INT);
    $stmt->bindParam(":control_class", $control_class, PDO::PARAM_INT);
    $stmt->bindParam(":control_phase", $control_phase, PDO::PARAM_INT);
    $stmt->bindParam(":control_number", $control_number, PDO::PARAM_STR);
    $stmt->bindParam(":control_current_maturity", $control_current_maturity, PDO::PARAM_INT);
    $stmt->bindParam(":control_desired_maturity", $control_desired_maturity, PDO::PARAM_INT);
    $stmt->bindParam(":control_priority", $control_priority, PDO::PARAM_INT);
    $stmt->bindParam(":family", $family, PDO::PARAM_INT);
    $stmt->bindParam(":mitigation_percent", $mitigation_percent, PDO::PARAM_INT);
    $stmt->bindParam(":control_status", $control_status, PDO::PARAM_INT);
    $stmt->execute();
    
    $control_id = $db->lastInsertId();

    if ($has_ce_design && function_exists('ce_design_persist_control_save')) {
        ce_design_persist_control_save((int) $control_id, $control);
    }

    if(count($control_type) > 0) {
        foreach ($control_type as $type) {
            $stmt = $db->prepare("INSERT INTO `framework_control_type_mappings` (`control_id`, `control_type_id`) VALUES (:control_id, :control_type_id)");
            $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
            $stmt->bindParam(":control_type_id", $type, PDO::PARAM_INT);
            $stmt->execute();
        }
    }
    if(isset($control['map_frameworks'])&&count($control['map_frameworks'])>0) save_control_to_frameworks($control_id, $control['map_frameworks']);
    else if(count($framework_ids)>0) save_control_to_framework_by_ids($control_id, $framework_ids);

    // Update affected assets and asset groups
    if(isset($control['mapped_assets']) && is_array($control['mapped_assets'])) save_control_to_assets($control_id, $control['mapped_assets']);

    if (!function_exists('ce_control_group_save_catalog')) {
        require_once realpath(__DIR__ . '/ce_aggregation.php');
    }
    ce_control_group_save_catalog((int) $control_id, $control);

    // Ensure manually created control is registered in cm_legacy_control_registry so it is visible under Unified RBAC scope
    if ($control_id > 0 && function_exists('table_exists') && table_exists('cm_legacy_control_registry')) {
        $regUid = (int) ($_SESSION['uid'] ?? 0);
        $regStmt = $db->prepare(
            "INSERT IGNORE INTO cm_legacy_control_registry
                (framework_control_id, source_type, source_created_by, source_created_at,
                 classification, lifecycle_status, governance_status, mapping_eligible,
                 scope_type, scope_resolution_method, duplicate_group_key, is_cm_bridge,
                 created_by, updated_by)
             VALUES
                (:fcid, 'MANUAL', :uid, NOW(),
                 'BUSINESS', 'ACTIVE', 'APPROVED', 1,
                 'UNASSIGNED', 'UNRESOLVED', :dkey, 0,
                 :cby, :uby)"
        );
        $regStmt->execute([
            ':fcid' => (int) $control_id,
            ':uid' => $regUid > 0 ? $regUid : null,
            ':dkey' => hash('sha256', mb_strtolower(trim((string) $short_name), 'UTF-8')),
            ':cby' => $regUid > 0 ? $regUid : null,
            ':uby' => $regUid > 0 ? $regUid : null,
        ]);
    }

    // Close the database connection
    db_close($db);

    // If customization extra is enabled
    if(customization_extra())
    {
        // Include the extra
        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

        // If there is error in saving custom asset values, return false
        if(save_custom_field_values($control_id, "control") != true)
        {
            delete_framework_control($control_id);
            return false;
        }
    }

    $user = isset($_SESSION['user'])?$_SESSION['user']:"";
    $uid = isset($_SESSION['uid'])?$_SESSION['uid']:"";
    $message = "A new control named \"{$short_name}\" was created by username \"" . $user . "\".";
    write_log((int)$control_id + 1000, $uid, $message, "control");
    
    return $control_id;
}

/********************************************
 * FUNCTION: UPDATE FRAMEWORK CONTROL BY ID *
 ********************************************/
function update_framework_control($control_id, $control){
    global $lang;

    // LEG-P2-02: Unconditional cm_bridge protection + Legacy Read-Only Guard
    require_once realpath(__DIR__ . '/cm/CmLegacyControlReadOnlyGuard.php');
    $guardDb = db_open();
    try {
        \Cm\CmLegacyControlReadOnlyGuard::assertLegacyMutable($guardDb, (int) $control_id, (int) ($_SESSION['uid'] ?? 0), 'update_framework_control', 'LEGACY_UI');
    } catch (\Cm\CmAuthorizationException $e) {
        db_close($guardDb);
        set_alert(true, 'bad', $e->getMessage());
        return false;
    }
    db_close($guardDb);

    $required_error = governance_validate_control_catalog_required($control);
    if ($required_error !== null) {
        set_alert(true, 'bad', $required_error);

        return false;
    }

    $short_name = isset($control['short_name']) ? $control['short_name'] : "";
    $long_name = isset($control['long_name']) ? $control['long_name'] : "";
    $description = isset($control['description']) ? $control['description'] : "";
    $supplemental_guidance = isset($control['supplemental_guidance']) ? $control['supplemental_guidance'] : "";
    $framework_ids = !empty($control['framework_ids']) ? (is_array($control['framework_ids']) ? $control['framework_ids'] : explode(",", $control['framework_ids'])) : [];
    $control_owner = isset($control['control_owner']) ? (int)$control['control_owner'] : 0;
    $control_class = isset($control['control_class']) ? (int)$control['control_class'] : 0;
    $control_phase = isset($control['control_phase']) ? (int)$control['control_phase'] : 0;
    $control_number = isset($control['control_number']) ? $control['control_number'] : "";
    $control_current_maturity = isset($control['control_current_maturity']) ? (int)$control['control_current_maturity'] : 0;
    $control_desired_maturity = isset($control['control_desired_maturity']) ? (int)$control['control_desired_maturity'] : 0;
    $control_priority = isset($control['control_priority']) ? (int)$control['control_priority'] : 0;
    $control_type = isset($control['control_type']) ? $control['control_type'] : [];
    $control_status = isset($control['control_status']) ? (int)$control['control_status'] : 1;
    $family = isset($control['family']) ? (int)$control['family'] : 0;
    $mitigation_percent = isset($control['mitigation_percent']) ? (int)$control['mitigation_percent'] : 0;

    if (!function_exists('ce_resolve_design_percent_for_control')) {
        require_once realpath(__DIR__ . '/ce_design_operating.php');
    }
    $has_ce_design = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');
    $ce_design_percent = $has_ce_design ? ce_resolve_design_percent_for_control($control) : null;

    // Open the database connection
    $db = db_open();

    if ($has_ce_design) {
        $stmt = $db->prepare("UPDATE `framework_controls` SET `short_name`=:short_name, `long_name`=:long_name, `description`=:description, `supplemental_guidance`=:supplemental_guidance, `control_owner`=:control_owner, `control_class`=:control_class, `control_phase`=:control_phase, `control_number`=:control_number, `control_maturity`=:control_current_maturity, `desired_maturity`=:control_desired_maturity, `control_priority`=:control_priority, `family`=:family, `mitigation_percent`=:mitigation_percent, `control_status`=:control_status, `ce_design_percent`=:ce_design_percent WHERE id=:id;");
        $stmt->bindValue(':ce_design_percent', $ce_design_percent);
    } else {
        $stmt = $db->prepare("UPDATE `framework_controls` SET `short_name`=:short_name, `long_name`=:long_name, `description`=:description, `supplemental_guidance`=:supplemental_guidance, `control_owner`=:control_owner, `control_class`=:control_class, `control_phase`=:control_phase, `control_number`=:control_number, `control_maturity`=:control_current_maturity, `desired_maturity`=:control_desired_maturity, `control_priority`=:control_priority, `family`=:family, `mitigation_percent`=:mitigation_percent, `control_status`=:control_status WHERE id=:id;");
    }
    $stmt->bindParam(":short_name", $short_name, PDO::PARAM_STR, 100);
    $stmt->bindParam(":long_name", $long_name, PDO::PARAM_STR);
    $stmt->bindParam(":description", $description, PDO::PARAM_STR);
    $stmt->bindParam(":supplemental_guidance", $supplemental_guidance, PDO::PARAM_STR);
    $stmt->bindParam(":control_owner", $control_owner, PDO::PARAM_INT);
    $stmt->bindParam(":control_class", $control_class, PDO::PARAM_INT);
    $stmt->bindParam(":control_phase", $control_phase, PDO::PARAM_INT);
    $stmt->bindParam(":control_number", $control_number, PDO::PARAM_STR);
    $stmt->bindParam(":control_current_maturity", $control_current_maturity, PDO::PARAM_INT);
    $stmt->bindParam(":control_desired_maturity", $control_desired_maturity, PDO::PARAM_INT);
    $stmt->bindParam(":control_priority", $control_priority, PDO::PARAM_INT);
    $stmt->bindParam(":family", $family, PDO::PARAM_INT);
    $stmt->bindParam(":mitigation_percent", $mitigation_percent, PDO::PARAM_INT);
    $stmt->bindParam(":control_status", $control_status, PDO::PARAM_INT);
    $stmt->bindParam(":id", $control_id, PDO::PARAM_INT);
    $stmt->execute();

    if ($has_ce_design && function_exists('ce_design_persist_control_save')) {
        ce_design_persist_control_save((int) $control_id, $control);
    }
    
    $stmt = $db->prepare("DELETE FROM `framework_control_type_mappings` WHERE `control_id` = :control_id");
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
    $stmt->execute();

    if(count($control_type) > 0) {
        foreach ($control_type as $type) {
            $stmt = $db->prepare("INSERT INTO `framework_control_type_mappings` (`control_id`, `control_type_id`) VALUES (:control_id, :control_type_id)");
            $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
            $stmt->bindParam(":control_type_id", $type, PDO::PARAM_INT);
            $stmt->execute();
        }
    }
    // Close the database connection
    db_close($db);
    
    if(isset($control['map_frameworks'])) save_control_to_frameworks($control_id, $control['map_frameworks']);
    else if(count($framework_ids)>0) save_control_to_framework_by_ids($control_id, $framework_ids);

    // Update affected assets and asset groups
    if(isset($control['mapped_assets'])) save_control_to_assets($control_id, $control['mapped_assets']);

    if (!function_exists('ce_control_group_save_catalog')) {
        require_once realpath(__DIR__ . '/ce_aggregation.php');
    }
    ce_control_group_save_catalog((int) $control_id, $control);
    
    // If customization extra is enabled
    if(customization_extra())
    {
        // Include the extra
        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

        save_custom_field_values($control_id, "control");
    }

    $user = isset($_SESSION['user'])?$_SESSION['user']:"";
    $uid = isset($_SESSION['uid'])?$_SESSION['uid']:"";
    $message = "A control named \"{$short_name}\" was updated by username \"" . $user . "\".";
    write_log((int)$control_id + 1000, $uid, $message, "control");
    
    // Add residual risk scoring history
    add_residual_risk_scoring_histories_for_control($control_id);
    
    return true;
}

/***************************************************************
 * FUNCTION: ADD RESIDUAL RISK SCORING HISTORIES FOR A CONTROL *
 ***************************************************************/
function add_residual_risk_scoring_histories_for_control($control_id)
{
    // Open the database connection
    $db = db_open();

    $stmt = $db->prepare("SELECT DISTINCT(risk_id) FROM `mitigations` m INNER JOIN `mitigation_to_controls` mtc ON m.id=mtc.mitigation_id WHERE mtc.control_id=:control_id; ");
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $risk_ids = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
    foreach($risk_ids as $risk_id){
        // Add residual risk score
        $residual_risk = get_residual_risk(risk_get_display_id((int) $risk_id));
        add_residual_risk_scoring_history($risk_id, $residual_risk);
    }

    // Close the database connection
    db_close($db);
}

/**
 * GOV-CM-04: Inspect blocking and historical references for a framework_control_id.
 * Must be called inside a transaction after locking the framework_controls row (FOR UPDATE).
 *
 * @return array{cm_implementations:int,live_rce:int,live_mitigations:int,tests:int,historical_rce:int}
 */
function framework_control_delete_references(PDO $db, int $control_id): array
{
    $refs = [
        'cm_implementations' => 0,
        'live_rce' => 0,
        'live_mitigations' => 0,
        'tests' => 0,
        'historical_rce' => 0,
    ];

    if (function_exists('table_exists') && table_exists('cm_control_implementations')) {
        $s = $db->prepare('SELECT COUNT(*) FROM cm_control_implementations WHERE framework_control_id = :id');
        $s->bindValue(':id', $control_id, PDO::PARAM_INT);
        $s->execute();
        $refs['cm_implementations'] = (int) $s->fetchColumn();
    }

    if (function_exists('table_exists') && table_exists('risk_control_effectiveness')) {
        $s = $db->prepare('SELECT COUNT(*) FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id WHERE rce.control_id = :id');
        $s->bindValue(':id', $control_id, PDO::PARAM_INT);
        $s->execute();
        $refs['live_rce'] = (int) $s->fetchColumn();

        $sHist = $db->prepare('SELECT COUNT(*) FROM risk_control_effectiveness WHERE control_id = :id');
        $sHist->bindValue(':id', $control_id, PDO::PARAM_INT);
        $sHist->execute();
        $refs['historical_rce'] = (int) $sHist->fetchColumn();
    }

    if (function_exists('table_exists') && table_exists('mitigation_to_controls') && table_exists('mitigations')) {
        $s = $db->prepare('SELECT COUNT(*) FROM mitigation_to_controls mtc INNER JOIN mitigations m ON m.id = mtc.mitigation_id INNER JOIN risks r ON r.id = m.risk_id WHERE mtc.control_id = :id');
        $s->bindValue(':id', $control_id, PDO::PARAM_INT);
        $s->execute();
        $refs['live_mitigations'] = (int) $s->fetchColumn();
    }

    if (function_exists('table_exists') && table_exists('framework_control_tests')) {
        $s = $db->prepare('SELECT COUNT(*) FROM framework_control_tests WHERE framework_control_id = :id');
        $s->bindValue(':id', $control_id, PDO::PARAM_INT);
        $s->execute();
        $refs['tests'] = (int) $s->fetchColumn();
    }

    return $refs;
}

/**************************************
 * FUNCTION: DELETE FRAMEWORK CONTROL *
 **************************************/
function delete_framework_control($control_id){
    $control_id = (int) $control_id;
    if ($control_id <= 0) {
        return false;
    }

    // Open the database connection
    $db = db_open();

    // LEG-P2-02: Unconditional cm_bridge protection + Legacy Read-Only Guard
    require_once realpath(__DIR__ . '/cm/CmLegacyControlReadOnlyGuard.php');
    try {
        \Cm\CmLegacyControlReadOnlyGuard::assertLegacyMutable($db, $control_id, (int) ($_SESSION['uid'] ?? 0), 'delete_framework_control', 'LEGACY_UI');
    } catch (\Cm\CmAuthorizationException $e) {
        db_close($db);
        if (function_exists('set_alert')) {
            set_alert(true, 'bad', $e->getMessage());
        }
        return false;
    }

    $control = get_framework_control($control_id);

    $ownTx = !$db->inTransaction();
    try {
        if ($ownTx) {
            $db->beginTransaction();
        }

        // Lock target row to prevent TOCTOU race with concurrent reference creation
        $lock = $db->prepare('SELECT id FROM `framework_controls` WHERE id = :id FOR UPDATE');
        $lock->bindValue(':id', $control_id, PDO::PARAM_INT);
        $lock->execute();
        $exists = (bool) $lock->fetchColumn();

        $refs = framework_control_delete_references($db, $control_id);

        // GOV-CM-04: Strictly block deletion when referenced by CM implementations or live risk controls
        if ($refs['cm_implementations'] > 0 || $refs['live_rce'] > 0 || $refs['live_mitigations'] > 0) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            db_close($db);

            $reasons = [];
            if ($refs['cm_implementations'] > 0) {
                $reasons[] = "cm_control_implementations ({$refs['cm_implementations']})";
            }
            if ($refs['live_rce'] > 0) {
                $reasons[] = "live risk_control_effectiveness ({$refs['live_rce']})";
            }
            if ($refs['live_mitigations'] > 0) {
                $reasons[] = "live mitigation_to_controls ({$refs['live_mitigations']})";
            }
            $reasonText = implode(', ', $reasons);
            error_log("[GOV-CM-04] Blocked delete_framework_control({$control_id}): referenced by {$reasonText}");
            if (function_exists('set_alert')) {
                set_alert(true, 'bad', "Cannot delete control #{$control_id}: referenced by {$reasonText}.");
            }
            return false;
        }

        if ($exists) {
            // Preserve history via soft-delete if tests OR historical RCE records exist
            if ($refs['tests'] > 0 || $refs['historical_rce'] > 0) {
                $stmt = $db->prepare("UPDATE `framework_controls` SET deleted=1 WHERE id=:id");
                $stmt->bindValue(":id", $control_id, PDO::PARAM_INT);
                $stmt->execute();
                if (function_exists('table_exists') && table_exists('cm_legacy_control_registry')) {
                    $db->prepare("UPDATE `cm_legacy_control_registry` SET lifecycle_status = 'RETIRED' WHERE framework_control_id = :id")
                        ->execute([':id' => $control_id]);
                }
            } else {
                // Clean up CM child rows with FKs pointing to framework_controls / cm_legacy_control_registry
                if (function_exists('table_exists')) {
                    if (table_exists('cm_measure_source_map')) {
                        $db->prepare(
                            'DELETE FROM `cm_measure_source_map`
                             WHERE source_framework_control_id = :id
                                OR source_legacy_registry_id IN (SELECT id FROM `cm_legacy_control_registry` WHERE framework_control_id = :id2)'
                        )->execute([':id' => $control_id, ':id2' => $control_id]);
                    }
                    if (table_exists('cm_legacy_enterprise_map') && table_exists('cm_legacy_control_registry')) {
                        $db->prepare(
                            'DELETE FROM `cm_legacy_enterprise_map`
                             WHERE legacy_registry_id IN (SELECT id FROM `cm_legacy_control_registry` WHERE framework_control_id = :id)'
                        )->execute([':id' => $control_id]);
                    }
                    if (table_exists('cm_legacy_control_measure_map')) {
                        $db->prepare('DELETE FROM `cm_legacy_control_measure_map` WHERE framework_control_id = :id')
                            ->execute([':id' => $control_id]);
                    }
                    if (table_exists('cm_control_family_framework_map')) {
                        $db->prepare('DELETE FROM `cm_control_family_framework_map` WHERE framework_control_id = :id')
                            ->execute([':id' => $control_id]);
                    }
                    if (table_exists('cm_legacy_control_registry')) {
                        $db->prepare('DELETE FROM `cm_legacy_control_registry` WHERE framework_control_id = :id')
                            ->execute([':id' => $control_id]);
                    }
                }
                $stmt = $db->prepare("DELETE FROM `framework_controls` WHERE id=:id");
                $stmt->bindValue(":id", $control_id, PDO::PARAM_INT);
                $stmt->execute();
            }
        }

        $stmt = $db->prepare("DELETE FROM `framework_control_type_mappings` WHERE `control_id` = :control_id");
        $stmt->bindValue(":control_id", $control_id, PDO::PARAM_INT);
        $stmt->execute();

        // Delete all current control asset relations
        $stmt = $db->prepare("DELETE FROM `control_to_assets` WHERE control_id=:control_id;");
        $stmt->bindValue(":control_id", $control_id, PDO::PARAM_INT);
        $stmt->execute();
        // Delete all current control asset group relations
        $stmt = $db->prepare("DELETE FROM `control_to_asset_groups` WHERE control_id=:control_id;");
        $stmt->bindValue(":control_id", $control_id, PDO::PARAM_INT);
        $stmt->execute();

        if ($ownTx && $db->inTransaction()) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);
        error_log("[GOV-CM-04] Failed delete_framework_control({$control_id}): " . $e->getMessage());
        return false;
    }

    // Close the database connection
    db_close($db);

    if ($exists && $refs['tests'] === 0 && $refs['historical_rce'] === 0) {
        cleanup_after_delete("framework_controls");
    }

    // If customization extra is enabled, delete custom_control_data related with framework ID
    if(customization_extra())
    {
        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
        delete_custom_data_by_row_id($control_id, "control");
    }

    $user = isset($_SESSION['user'])?$_SESSION['user']:"";
    $uid = isset($_SESSION['uid'])?$_SESSION['uid']:"";
    if (empty($control)) {
        $message = "A missing control (ID:{$control_id}) was cleaned up by user '{$user}'.";
    } else {
        $message = "A control named '{$control['short_name']}' was deleted by user '{$user}'.";
    }
    write_log((int)$control_id + 1000, $uid, $message, "control");

    // Add residual risk scoring history
    add_residual_risk_scoring_histories_for_control($control_id);

    return true;
}

/*****************************************
 * FUNCTION: GET FRAMEWORK CONTROL BY ID *
 *****************************************/
function get_framework_control($id){
    $id = (int) $id;
    if ($id <= 0) {
        return [];
    }

    if (!function_exists('customization_extra') || !customization_extra()) {
        // Only use request-scoped control graph if already preloaded in this request;
        // never pay a full ~3,800-control graph build just to fetch 1 control by PK.
        if (!empty($GLOBALS['ce_control_graph']['loaded'])
            && function_exists('ce_control_graph_get_framework_control')
            && ce_control_graph_enabled()
        ) {
            $cached = ce_control_graph_get_framework_control($id);
            if ($cached !== []) {
                return $cached;
            }
        }
    }

    return get_framework_control_compute($id);
}

/**
 * @return array<string, mixed>
 */
function get_framework_control_compute($id){
    // Open the database connection
    $db = db_open();

    $stmt = $db->prepare("
        SELECT t1.*, IFNULL(GROUP_CONCAT(DISTINCT m.framework), '') framework_ids, t2.name control_class_name, t3.name control_priority_name, t4.name family_short_name, group_concat(distinct ctype.value) control_type_ids
        FROM `framework_controls` t1 
            LEFT JOIN `framework_control_mappings` m on t1.id=m.control_id
            LEFT JOIN `control_class` t2 on t1.control_class=t2.value
            LEFT JOIN `control_priority` t3 on t1.control_priority=t3.value
            LEFT JOIN `family` t4 on t1.family=t4.value
            LEFT JOIN `framework_control_type_mappings` t5 on t1.id=t5.control_id
            LEFT JOIN `control_type` ctype on ctype.value=t5.control_type_id
        WHERE t1.id=:id
        GROUP BY t1.id;
        "
    );
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();
    
    $control = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($control) {
        // If customization extra is enabled
        if(customization_extra()) {
            // Include the extra
            require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
            $custom_values = get_custom_value_by_row_id($id, "control");
            $control['custom_values'] = $custom_values;
        }
    } else {
        $control = [];
    }
    // Close the database connection
    db_close($db);
    
    return $control;
}

/**********************************************
 * FUNCTION: GET AVAILABLE CONTROL CLASS List *
 **********************************************/
function getAvailableControlClassList($control_framework=""){
    // Open the database connection
    $db = db_open();
    
    $sql = "
        SELECT t2.*
        FROM `framework_controls` t1 
            LEFT JOIN `control_class` t2 on t1.control_class=t2.value
            LEFT JOIN `framework_control_mappings` m on t1.id=m.control_id
        WHERE t2.value is not null AND t1.deleted=0";
    if($control_framework && is_array($control_framework)){
        $where = [0];
        $where_or_ids = [];
        foreach($control_framework as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "m.control_id is NULL";
                }
                else
                {
                    $where_or_ids[] = $val;
                }
            }
        }
        $where[] = "FIND_IN_SET(m.framework, '".implode(",", $where_or_ids)."')";
        
        $sql .= " AND (". implode(" OR ", $where) . ")";

    } else{
        $sql .= " AND 1 ";
    }
    $sql .= "
        GROUP BY
            t2.value
    ";
    
    $stmt = $db->prepare($sql);
    
    $stmt->execute();

    $results = $stmt->fetchAll();
    
    // Close the database connection
    db_close($db);

    return $results;
}

/**********************************************
 * FUNCTION: GET AVAILABLE CONTROL PHASE List *
 **********************************************/
function getAvailableControlPhaseList($control_framework=""){
    // Open the database connection
    $db = db_open();
    
    $sql = "
        SELECT t2.*
        FROM `framework_controls` t1 
            LEFT JOIN `control_phase` t2 on t1.control_phase=t2.value
            LEFT JOIN `framework_control_mappings` m on t1.id=m.control_id
        WHERE t2.value is not null AND t1.deleted=0";
    if($control_framework && is_array($control_framework)){
        $where = [0];
        $where_or_ids = [];
        foreach($control_framework as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "m.control_id is NULL";
                }
                else
                {
                    $where_or_ids[] = $val;
                }
            }
        }
        $where[] = "FIND_IN_SET(m.framework, '".implode(",", $where_or_ids)."')";
        
        $sql .= " AND (". implode(" OR ", $where) . ")";

    } else{
        $sql .= " AND 1 ";
    }
    $sql .= "
        GROUP BY
            t2.value
    ";
    $stmt = $db->prepare($sql);
    
    $stmt->execute();

    $results = $stmt->fetchAll();
    
    // Close the database connection
    db_close($db);

    return $results;
}

/**********************************************
 * FUNCTION: GET AVAILABLE CONTROL OWNER List *
 **********************************************/
function getAvailableControlOwnerList($control_framework=""){
    // Open the database connection
    $db = db_open();
    
    $sql = "
        SELECT t2.value, t2.username, t2.name
        FROM `framework_controls` t1 
            LEFT JOIN `user` t2 on t1.control_owner=t2.value
            LEFT JOIN `framework_control_mappings` m on t1.id=m.control_id
        WHERE t2.value is not null AND t1.deleted=0";
    if($control_framework && is_array($control_framework)){
        $where = [0];
        $where_or_ids = [];
        foreach($control_framework as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "m.control_id is NULL";
                }
                else
                {
                    $where_or_ids[] = $val;
                }
            }
        }
        $where[] = "FIND_IN_SET(m.framework, '".implode(",", $where_or_ids)."')";
        
        $sql .= " AND (". implode(" OR ", $where) . ")";

    } else{
        $sql .= " AND 1 ";
    }
    $sql .= "
        GROUP BY
            t2.value
    ";
    $stmt = $db->prepare($sql);
    
    $stmt->execute();

    $results = $stmt->fetchAll();
    
    // Close the database connection
    db_close($db);

    return $results;
}

/***********************************************
 * FUNCTION: GET AVAILABLE CONTROL FAMILY LIST *
 ***********************************************/
function getAvailableControlFamilyList($control_framework=""){
    // Open the database connection
    $db = db_open();
    
    $sql = "
        SELECT t2.*
        FROM `framework_controls` t1 
            LEFT JOIN `family` t2 on t1.family=t2.value
            LEFT JOIN `framework_control_mappings` m on t1.id=m.control_id
        WHERE t2.value is not null AND t1.deleted=0";
    if($control_framework && is_array($control_framework)){
        $where = [0];
        $where_or_ids = [];
        foreach($control_framework as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "m.control_id is NULL";
                }
                else
                {
                    $where_or_ids[] = $val;
                }
            }
        }
        $where[] = "FIND_IN_SET(m.framework, '".implode(",", $where_or_ids)."')";
        
        $sql .= " AND (". implode(" OR ", $where) . ")";

    } else{
        $sql .= " AND 1 ";
    }
    $sql .= "
        GROUP BY
            t2.value
    ";
    $stmt = $db->prepare($sql);
    
    $stmt->execute();

    $results = $stmt->fetchAll();
    
    // Close the database connection
    db_close($db);

    return $results;
}

/**************************************************
 * FUNCTION: GET AVAILABLE CONTROL FRAMEWORK LIST *
 **************************************************/
function getAvailableControlFrameworkList($alphabetical_order=false){
    // Open the database connection
    $db = db_open();
    
    $sql = "
        SELECT t1.*
        FROM `frameworks` t1
            LEFT JOIN `framework_control_mappings` m ON m.framework=t1.value
            LEFT JOIN `framework_controls` t2 ON m.control_id=t2.id AND t2.deleted=0
        WHERE t1.`status`=1 
        GROUP BY t1.value
        ;
    ";

    // Get available framework list
    $stmt = $db->prepare($sql);
    
    $stmt->execute();

    $frameworks = $stmt->fetchAll();
    
    // Try decrypt
//    foreach($results as &$result){
//        $result['name'] = try_decrypt($result['name']);
//        $result['description'] = try_decrypt($result['description']);
//    }
    
    // Close the database connection
    db_close($db);
    
    $all_frameworks = get_frameworks(1);
    $all_parent_frameworks = array();

    foreach($frameworks as $framework)
    {
        $parent_frameworks = array();
        get_parent_frameworks($all_frameworks, $framework['value'], $parent_frameworks);
        $all_parent_frameworks = array_merge($all_parent_frameworks, $parent_frameworks);
    }

    $results = array();
    $ids = array();
    if($alphabetical_order == true) usort($all_parent_frameworks, function($a, $b){return strcmp($a["name"], $b["name"]);});
    // Get unique array
    foreach($all_parent_frameworks as $result){
        if(!in_array($result['value'], $ids))
        {
            $results[] = $result;
            $ids[] = $result['value'];
        }
    }

    return $results;
}

/*******************************************************
 * FUNCTION: GET HAS BEEN AUDIT FRAMEWORK CONTROL LIST *
 *******************************************************/
function getHasBeenAuditFrameworkControlList()
{
    // Open the database connection
    $db = db_open();
    
    $sql = "
        SELECT t1.id value, t1.short_name name
        FROM 
            `framework_controls` t1 
            LEFT JOIN `framework_control_test_audits` t2 ON t1.id=t2.framework_control_id
        WHERE
             t2.id IS NOT NULL
        GROUP BY 
            t1.id
        ;
    ";

    // Get available framework list
    $stmt = $db->prepare($sql);
    
    $stmt->execute();

    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Close the database connection
    db_close($db);

    return $results;
}

/***********************************************
 * FUNCTION: GET HAS BEEN AUDIT FRAMEWORK LIST *
 ***********************************************/
function getHasBeenAuditFrameworkList(){
    // Open the database connection
    $db = db_open();
    
    $sql = "
        SELECT t1.value, t1.name, t1.description
        FROM `frameworks` t1
            LEFT JOIN `framework_control_mappings` m ON t1.value=m.framework
            LEFT JOIN `framework_controls` t2 ON m.control_id=t2.id AND t2.deleted=0
            LEFT JOIN `framework_control_test_audits` t3 ON t2.id=t3.framework_control_id
        WHERE
             t3.id IS NOT NULL
        GROUP BY 
            t1.value
        ;
    ";

    // Get available framework list
    $stmt = $db->prepare($sql);
    
    $stmt->execute();

    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Try decrypt
    foreach($results as &$result){
        $result['name'] = try_decrypt($result['name']);
        $result['description'] = try_decrypt($result['description']);
    }
    
    // Close the database connection
    db_close($db);

    return $results;
}

/*************************************************
 * FUNCTION: GET AVAILABLE CONTROL PRIORITY LIST *
 *************************************************/
function getAvailableControlPriorityList($control_framework=""){
    // Open the database connection
    $db = db_open();
    
    $sql = "
        SELECT t2.*
        FROM `framework_controls` t1 
            LEFT JOIN `control_priority` t2 on t1.control_priority=t2.value 
            LEFT JOIN `framework_control_mappings` m on t1.id=m.control_id
        WHERE t2.value is not null AND t1.deleted=0";
    if($control_framework && is_array($control_framework)){
        $where = [0];
        $where_or_ids = [];
        foreach($control_framework as $val){
            $val = (int)$val;
            if($val)
            {
                // If unassigned option.
                if($val == -1)
                {
                    $where[] = "m.control_id is NULL";
                }
                else
                {
                    $where_or_ids[] = $val;
                }
            }
        }
        $where[] = "FIND_IN_SET(m.framework, '".implode(",", $where_or_ids)."')";
        
        $sql .= " AND (". implode(" OR ", $where) . ")";

    } else{
        $sql .= " AND 1 ";
    }
    $sql .= "
        GROUP BY
            t2.value
    ORDER BY
        CAST(t2.name AS UNSIGNED), t2.name ASC
    ";
    $stmt = $db->prepare($sql);
    
    $stmt->execute();

    $results = $stmt->fetchAll();
    
    // Close the database connection
    db_close($db);

    return $results;
}

/*********************************************
 * FUNCTION: GET AVAILABLE CONTROL TYPE LIST *
 *********************************************/
function getAvailableControlTypeList($control_framework=""){
    // Open the database connection
    $db = db_open();
    
    $stmt = $db->prepare("");
    
    $stmt->execute();

    $results = $stmt->fetchAll();
    
    // Close the database connection
    db_close($db);

    return $results;
}

/**************************************************
 * FUNCTION: GET DOCUMENT VERSIONS BY DOCUMENT ID *
 **************************************************/
function get_document_versions_by_id($id) {

    // Open the database connection
    $db = db_open();
    if (team_separation_extra()) {

        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
        $where = get_user_teams_query_for_documents("t1" , false);

    } else {
        
        $where = " 1";

    }

    $sql = "
        SELECT
            t1.*, t2.version file_version, t2.unique_name, t2.timestamp file_upload_time, t3.value as status
        FROM 
            `documents` t1 
            INNER JOIN `compliance_files` t2 ON t1.id=t2.ref_id AND t2.ref_type='documents'
            LEFT JOIN `document_status` t3 ON t1.document_status=t3.value
        WHERE 
            t1.id=:id AND {$where}
        ORDER BY 
            t2.version;
    ";
    $stmt = $db->prepare($sql);
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Close the database connection
    db_close($db);

    return $results;

}

/*****************************************
 * FUNCTION: GET DOCUMENT BY DOCUMENT ID *
 *****************************************/
function get_document_by_id($id)
{
    // Open the database connection
    $db = db_open();
    if(team_separation_extra()){
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
        $where = get_user_teams_query_for_documents("t1" , false);
    } else $where = " 1";

    $sql = "
        SELECT t1.*, t2.version file_version, t2.unique_name, t2.name file_name, t2.size file_size, t3.value as status
        FROM `documents` t1 
            LEFT JOIN `compliance_files` t2 ON t1.file_id=t2.id
            LEFT JOIN `document_status` t3 ON t1.document_status=t3.value
        WHERE t1.id=:id AND {$where}
        ;
    ";
    $stmt = $db->prepare($sql);
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Close the database connection
    db_close($db);
    
    return $result;
}

/********************************************
 * FUNCTION: GET DOCUMENTS BY DOCUMENT TYPE *
 ********************************************/
function get_documents($type="")
{
    // Open the database connection
    $db = db_open();

    $sql = "
        SELECT t1.*, t2.version file_version, t2.unique_name, t3.value as status
        FROM `documents` t1 
	    LEFT JOIN `compliance_files` t2 ON t1.file_id=t2.id
            LEFT JOIN `document_status` t3 ON t1.document_status=t3.value
    ";
    if(team_separation_extra()){
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
        $where = get_user_teams_query_for_documents("t1");
    } else $where = " WHERE 1";
    if($type) {
        $sql .= $where . " AND t1.document_type=:type";
    } else {
         $sql .= $where;
    }
    $sql .= " ORDER BY t1.document_type, t1.document_name";

    $stmt = $db->prepare($sql);
    if($type) $stmt->bindParam(":type", $type, PDO::PARAM_STR);
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Close the database connection
    db_close($db);

    return $results;
}

/************************************
 * FUNCTION: MAKE TREE OPTIONS HTML *
 ************************************/
function make_tree_options_html($options, $parent, &$html, $indent="", $selected=0){
    global $escaper;

    foreach($options as $option){
        if($option['parent'] == $parent){
            if($selected == $option['value']){
                $html .= "<option selected value='{$option['value']}'>{$indent}{$escaper->escapeHtml($option['name'])}</option>\n";
            }
            else{
                $html .= "<option value='{$option['value']}'>{$indent}{$escaper->escapeHtml($option['name'])}</option>\n";
            }
            make_tree_options_html($options, $option['value'], $html, "{$indent}&nbsp;&nbsp;", $selected);
        }
    }
}

/******************************
 * FUNCTION: ADD NEW DOCUMENT *
 ******************************/
function add_document($submitted_by, $document_type, $document_name, $control_ids, $framework_ids, $parent, $status, $creation_date, $last_review_date, $review_frequency, $next_review_date, $approval_date, $document_owner, $additional_stakeholders, $approver, $team_ids){
    global $lang, $escaper;

    // Open the database connection
    $db = db_open();
    
    // Check if the framework exists
    $stmt = $db->prepare("SELECT * FROM `documents` where document_name=:document_name AND document_type=:document_type ; ");
    $stmt->bindParam(":document_name", $document_name);
    $stmt->bindParam(":document_type", $document_type);
    $stmt->execute();
    $row = $stmt->fetch();
    if(isset($row[0])){
        set_alert(true, "bad", $escaper->escapeHtml($lang['DocumentNameExist']));
        return false;
    }
    // Create a document
    $stmt = $db->prepare("INSERT INTO `documents` (`submitted_by`, `document_type`, `document_name`, `control_ids`, `framework_ids`, `parent`, `document_status`, `file_id`, `creation_date`, `last_review_date`, `review_frequency`, `next_review_date`, `approval_date`, `document_owner`, `additional_stakeholders`, `approver`, `team_ids`) VALUES (:submitted_by, :document_type, :document_name, :control_ids, :framework_ids, :parent, :status, :file_id, :creation_date, :last_review_date, :review_frequency, :next_review_date, :approval_date, :document_owner, :additional_stakeholders, :approver, :team_ids)");
    $stmt->bindParam(":submitted_by", $submitted_by, PDO::PARAM_INT);
    $stmt->bindParam(":document_type", $document_type, PDO::PARAM_STR);
    $stmt->bindParam(":document_name", $document_name, PDO::PARAM_STR);
    $stmt->bindParam(":control_ids", $control_ids, PDO::PARAM_STR);
    $stmt->bindParam(":framework_ids", $framework_ids, PDO::PARAM_STR);
    $stmt->bindParam(":parent", $parent, PDO::PARAM_INT);
    $stmt->bindParam(":status", $status, PDO::PARAM_STR);
    $init_file_id = 0;
    $stmt->bindParam(":file_id", $init_file_id, PDO::PARAM_INT);
    $stmt->bindParam(":creation_date", $creation_date, PDO::PARAM_STR);
    $stmt->bindParam(":last_review_date", $last_review_date, PDO::PARAM_STR);
    $stmt->bindParam(":review_frequency", $review_frequency, PDO::PARAM_INT);
    $stmt->bindParam(":next_review_date", $next_review_date, PDO::PARAM_STR);
    $stmt->bindParam(":approval_date", $approval_date, PDO::PARAM_STR);
    $stmt->bindParam(":document_owner", $document_owner, PDO::PARAM_INT);
    $stmt->bindParam(":additional_stakeholders", $additional_stakeholders, PDO::PARAM_STR);
    $stmt->bindParam(":approver", $approver, PDO::PARAM_INT);
    $stmt->bindParam(":team_ids", $team_ids, PDO::PARAM_STR);

    $stmt->execute();

    $document_id = $db->lastInsertId();

    // Close the database connection
    db_close($db);

    // If submitted files are existing, save files
    if(!empty($_FILES['file'])){
        $files = $_FILES['file'];
        list($status, $file_ids, $errors) = upload_compliance_files($document_id, "documents", $files);
        if($file_ids){
            $file_id = $file_ids[0];
        }
    }

    // Check if error was happening in uploading files
    if(!empty($errors)) {
        // Delete added document if failed to upload a document file
        delete_document($document_id);
        $errors = array_unique($errors);
        foreach ($errors as $error) {
            set_alert(true, "bad", $error);
        }
        return false;
    } elseif(empty($file_id)) {
        // Delete added document if failed to upload a document file
        delete_document($document_id);
        set_alert(true, "bad", $lang['FailedToUploadFile']);
        return false;
    } else {
        $stmt = $db->prepare("UPDATE `documents` SET file_id=:file_id WHERE id=:document_id ");
        $stmt->bindParam(":file_id", $file_id, PDO::PARAM_INT);
        $stmt->bindParam(":document_id", $document_id, PDO::PARAM_INT);
        $stmt->execute();

        $submitted_by_name = get_user_name($submitted_by);
        $message = _lang('AuditLog_DocumentCreate', array('document_name' => $document_name, 'user_name' => $submitted_by_name), false);
        write_log(1000, $submitted_by, $message, "document");

        // If notification is enabled
        if (notification_extra()) {
            // Include the notification extra
            require_once(realpath(__DIR__ . '/../extras/notification/index.php'));

            // Send the notification
            notify_new_document($document_id);
        }

        return $document_id;
    }
}

/*****************************
 * FUNCTION: UPDATE DOCUMENT *
 *****************************/
function update_document($document_id, $updated_by, $document_type, $document_name, $control_ids, $framework_ids, $parent, $status, $creation_date, $last_review_date, $review_frequency, $next_review_date, $approval_date, $document_owner, $additional_stakeholders, $approver, $team_ids, $audit_log=true){
    global $lang, $escaper;
    
    // Open the database connection
    $db = db_open();
    if(team_separation_extra()){
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
        $where = get_user_teams_query_for_documents(false , false);
    } else $where = " 1";
    $sql = "SELECT * FROM `documents` where document_name=:document_name AND document_type=:document_type AND id<>:id AND {$where}; ";

    // Check if the document exists
    $stmt = $db->prepare($sql);
    $stmt->bindParam(":document_name", $document_name, PDO::PARAM_STR);
    $stmt->bindParam(":document_type", $document_type, PDO::PARAM_STR);
    $stmt->bindParam(":id", $document_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch();
    if(isset($row[0])){
        set_alert(true, "bad", $escaper->escapeHtml($lang['DocumentNameExist']));
        return false;
    }

    // Check permission for update this document with team separation
    $sql = "SELECT * FROM `documents` where id = :id AND {$where}; ";

    // Check if the document exists
    $stmt = $db->prepare($sql);
    $stmt->bindParam(":id", $document_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch();
    if(!$row[0]){
        set_alert(true, "bad", $escaper->escapeHtml($lang['NoModifyDocumentationPermission']));
        return false;
    }


    // Get the existing values for this document
    $stmt = $db->prepare("SELECT * FROM `documents` where id=:id;");
    $stmt->bindParam(":id", $document_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    // Create an array of before values
    $before = [
        'updated_by' => (int)$row['updated_by'],
    	'document_type' => $row['document_type'],
    	'document_name' => $row['document_name'],
    	'control_ids' => $row['control_ids'],
    	'framework_ids' => $row['framework_ids'],
    	'parent' => (int)$row['parent'],
    	'document_status' => $row['document_status'],
    	'creation_date' => $row['creation_date'],
    	'last_review_date' => $row['last_review_date'],
    	'review_frequency' => (int)$row['review_frequency'],
    	'next_review_date' => $row['next_review_date'],
    	'approval_date' => $row['approval_date'],
    	'document_owner' => (int)$row['document_owner'],
    	'additional_stakeholders' => $row['additional_stakeholders'],
    	'approver' => (int)$row['approver'],
    	'team_ids' => $row['team_ids'],
    ];

    // Create an array of after values
    $after = [
        'updated_by' => (int)$updated_by,
        'document_type' => $document_type,
        'document_name' => $document_name,
        'control_ids' => $control_ids,
        'framework_ids' => $framework_ids,
        'parent' => (int)$parent,
        'document_status' => $status,
        'creation_date' => $creation_date,
        'last_review_date' => $last_review_date,
        'review_frequency' => (int)$review_frequency,
        'next_review_date' => $next_review_date,
        'approval_date' => $approval_date,
        'document_owner' => (int)$document_owner,
        'additional_stakeholders' => $additional_stakeholders,
        'approver' => (int)$approver,
        'team_ids' => $team_ids,
    ];

    // If the notification extra is enabled then get the changes in a format the extra can use too
    if (notification_extra()) {
        [$changes, $changes_arr] = get_changes('document', $before, $after, 3);
    } else {
        $changes = get_changes('document', $before, $after);
    }

    // Update a document
    $stmt = $db->prepare("UPDATE `documents` SET `updated_by` = :updated_by, `document_type`=:document_type, `document_name`=:document_name, `control_ids`=:control_ids, `framework_ids`=:framework_ids, `parent`=:parent, `document_status`=:document_status, `creation_date`=:creation_date, `last_review_date`=:last_review_date, `review_frequency`=:review_frequency, `next_review_date`=:next_review_date, `approval_date`=:approval_date, `document_owner`=:document_owner, `additional_stakeholders`=:additional_stakeholders , `approver`=:approver, `team_ids`=:team_ids WHERE id=:document_id; ");
    $stmt->bindParam(":document_id", $document_id, PDO::PARAM_INT);
    $stmt->bindParam(":updated_by", $updated_by, PDO::PARAM_INT);
    $stmt->bindParam(":document_type", $document_type, PDO::PARAM_STR);
    $stmt->bindParam(":document_name", $document_name, PDO::PARAM_STR);
    $stmt->bindParam(":control_ids", $control_ids, PDO::PARAM_STR);
    $stmt->bindParam(":framework_ids", $framework_ids, PDO::PARAM_STR);
    $stmt->bindParam(":parent", $parent, PDO::PARAM_INT);
    $stmt->bindParam(":document_status", $status, PDO::PARAM_STR);
    $stmt->bindParam(":creation_date", $creation_date, PDO::PARAM_STR);
    $stmt->bindParam(":last_review_date", $last_review_date, PDO::PARAM_STR);
    $stmt->bindParam(":review_frequency", $review_frequency, PDO::PARAM_INT);
    $stmt->bindParam(":next_review_date", $next_review_date, PDO::PARAM_STR);
    $stmt->bindParam(":approval_date", $approval_date, PDO::PARAM_STR);
    $stmt->bindParam(":document_owner", $document_owner, PDO::PARAM_STR);
    $stmt->bindParam(":additional_stakeholders", $additional_stakeholders, PDO::PARAM_STR);
    $stmt->bindParam(":approver", $approver, PDO::PARAM_INT);
    $stmt->bindParam(":team_ids", $team_ids, PDO::PARAM_STR);
    $stmt->execute();

    // Close the database connection
    db_close($db);

    // If submitted files are existing, save files
    if(!empty($_FILES['file'])){
        $document = get_document_by_id($document_id);
        $version = $document['file_version'] + 1;

        $files = $_FILES['file'];
        list($status, $file_ids, $errors) = upload_compliance_files($document_id, "documents", $files, $version);
        if($file_ids){
            $file_id = $file_ids[0];
        }
    }

    // Check if error was happen in uploading files
    if(!empty($errors)){
        $errors = array_unique($errors);
        set_alert(true, "bad", implode(", ", $errors));
        return false;
    }elseif(!empty($file_id)){
        $stmt = $db->prepare("UPDATE `documents` SET file_id=:file_id WHERE id=:document_id ");
        $stmt->bindParam(":file_id", $file_id, PDO::PARAM_INT);
        $stmt->bindParam(":document_id", $document_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    // Only notify of the changes if there's any 
    if ($changes) {
        $updated_by_name = get_user_name($updated_by);
        $message = _lang('AuditLog_DocumentUpdates', array('document_name' => $document_name, 'document_id' => $document_id, 'user_name' => $updated_by_name, 'changes' => $changes), false);
        write_log(1000, $updated_by, $message, "document");

        // If notification is enabled
        if (notification_extra()) {
            // Include the notification extra
            require_once(realpath(__DIR__ . '/../extras/notification/index.php'));

            // Send the notification
            notify_document_update($document_id, ['changes' => $changes_arr]);
        }
    }

    return $document_id;
}

/*****************************
 * FUNCTION: DELETE DOCUMENT *
 *****************************/
function delete_document($document_id, $version=null)
{
    global $lang, $escaper;
    
    // Open the database connection
    $db = db_open();

    if(team_separation_extra()){
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
        $where = get_user_teams_query_for_documents(false , false);
    } else $where = " 1";

    // Check permission for delete this document with team separation
    $sql = "SELECT * FROM `documents` where id = :id AND {$where}; ";

    // Check if the document exists
    $stmt = $db->prepare($sql);
    $stmt->bindParam(":id", $document_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if(!$row){
        set_alert(true, "bad", $escaper->escapeHtml($lang['NoDeleteDocumentationPermission']));
        return false;
    }

    // Deletes documents only to have this version number
    if($version)
    {
        $stmt = $db->prepare("DELETE FROM compliance_files WHERE ref_id=:document_id AND ref_type='documents' AND version=:version; ");
        $stmt->bindParam(":document_id", $document_id, PDO::PARAM_INT);
        $stmt->bindParam(":version", $version, PDO::PARAM_INT);
        $stmt->execute();
    }
    // Deletes all documents by document ID
    else
    {
        $stmt = $db->prepare("DELETE FROM compliance_files WHERE ref_id=:document_id AND ref_type='documents'; ");
        $stmt->bindParam(":document_id", $document_id, PDO::PARAM_INT);
        $stmt->execute();

        $stmt = $db->prepare("DELETE FROM documents WHERE id=:document_id; ");
        $stmt->bindParam(":document_id", $document_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    $message = "The existing document ID \"".$document_id."\" was deleted by the \"" . $_SESSION['user'] . "\" user.";
    write_log(1000, $_SESSION['uid'], $message, "document");
    
    // Close the database connection
    db_close($db);
    
    return true;
}

/*****************************************
 * FUNCTION: GET DOCUMENT HIERARCHY TABS *
 *****************************************/
function get_document_hierarchy_tabs($type="")
{
    global $lang;
    global $escaper;
    
    echo "
        <table class='document-table' id='document-hierarchy-table'>
            <thead >
                <th data-options=\"field:'document_name'\" width='25%'>{$escaper->escapeHtml($lang['DocumentName'])}</th>
                <th data-options=\"field:'document_type'\" width='10%'>{$escaper->escapeHtml($lang['DocumentType'])}</th>
                <th data-options=\"field:'framework_names'\" width='20%'>{$escaper->escapeHtml($lang['ControlFrameworks'])}</th>
                <th data-options=\"field:'control_names'\" width='20%'>{$escaper->escapeHtml($lang['Controls'])}</th>
                <th data-options=\"field:'creation_date'\" width='9%'>{$escaper->escapeHtml($lang['CreationDate'])}</th>
                <th data-options=\"field:'approval_date'\" width='9%'>{$escaper->escapeHtml($lang['ApprovalDate'])}</th>
                <th data-options=\"field:'status'\" width='7%'>{$escaper->escapeHtml($lang['Status'])}</th>
            </thead>
        </table>
    ";
} 

/***************************************
 * FUNCTION: GET DOCUMENT TABULAR TABS *
 ***************************************/
function get_document_tabular_tabs($type, $document_id=0)
{
    global $lang;
    global $escaper;
    
    echo "
        <table class='document-table' id='{$type}-table'>
            <thead>
                <th data-options=\"field:'document_name'\" width='23%'>{$escaper->escapeHtml($lang['DocumentName'])}</th>
                <th data-options=\"field:'document_type'\" width='10%'>{$escaper->escapeHtml($lang['DocumentType'])}</th>
                <th data-options=\"field:'framework_names'\" width='18%'>{$escaper->escapeHtml($lang['ControlFrameworks'])}</th>
                <th data-options=\"field:'control_names'\" width='18%'>{$escaper->escapeHtml($lang['Controls'])}</th>
                <th data-options=\"field:'creation_date'\" width='9%'>{$escaper->escapeHtml($lang['CreationDate'])}</th>
                <th data-options=\"field:'approval_date'\" width='9%'>{$escaper->escapeHtml($lang['ApprovalDate'])}</th>
                <th data-options=\"field:'status'\" width='6%'>{$escaper->escapeHtml($lang['Status'])}</th>
                <th data-options=\"field:'actions'\" width='7%'>{$escaper->escapeHtml($lang['Actions'])}</th>
            </thead>
        </table>
    ";
}
 
/***********************************************
 * FUNCTION: GET DOCUMENTS DATA IN TREE FORMAT *
 ***********************************************/
function get_documents_as_treegrid($type){
    global $lang, $escaper;
    $filterRules = isset($_GET["filterRules"])?json_decode($_GET["filterRules"],true):array();
    $filtered_documents = array();
    $documents = get_documents($type);
    foreach($documents as &$document){
        $frameworks = get_frameworks_by_ids($document["framework_ids"]);
        $framework_names = implode(", ", array_map(function($framework){
            return $framework['name'];
        }, $frameworks));

        $control_ids = explode(",", $document["control_ids"]);
        $controls = get_framework_controls_by_filter("all", "all", "all", "all", "all", "all", "all", "all", "", $control_ids);
        $control_names = implode(", ", array_map(function($control){
            return $control['short_name'];
        }, $controls));

        // document filtering
        if(count($filterRules)>0) {
            foreach($filterRules as $filter){
                $value = $filter['value'];
                switch($filter['field']){
                    case "document_name":
                        if( stripos($document['document_name'], $value) === false ){
                            continue 3;
                        }
                        break;
                    case "document_type":
                        if( stripos($document['document_type'], $value) === false ){
                            continue 3;
                        }
                        break;
                    case "framework_names":
                        if( stripos($framework_names, $value) === false ){
                            continue 3;
                        }
                        break;
                    case "control_names":
                        if( stripos($control_names, $value) === false ){
                            continue 3;
                        }
                        break;
                    case "creation_date":
                        if( stripos(format_date($document['creation_date']), $value) === false ){
                            continue 3;
                        }
                        break;
                    case "approval_date":
                        if( stripos(format_date($document['approval_date']), $value) === false ){
                            continue 3;
                        }
                        break;
                    case "status":
                        if( stripos(get_name_by_value('document_status', $document['status']), $value) === false ){
                            continue 3;
                        }
                        break;
                }
            }
        }

        $document['value'] = $document['id'];
        $document['document_type'] = $escaper->escapeHtml($document['document_type']);
        $document['document_name'] = "<a class='text-info' href='".$_SESSION['base_url']."/governance/download.php?id=".$document['unique_name']."' >".$escaper->escapeHtml($document['document_name'])."</a>";
        $document['framework_ids'] = $escaper->escapeHtml($document['framework_ids']);
        $document['framework_names'] = $escaper->escapeHtml($framework_names);
        $document['control_ids'] = $escaper->escapeHtml($document['control_ids']);
        $document['control_names'] = $escaper->escapeHtml($control_names);
        $document['status'] = $escaper->escapeHtml(get_name_by_value('document_status', $document['status']));
        $document['creation_date'] = format_date($document['creation_date']);
        $document['approval_date'] = format_date($document['approval_date']);
        $document['actions'] = "
            <div class='text-center nowrap'>
                <a class='framework-block--edit mx-1' data-id='".((int)$document['id'])."'><i class='fa fa-edit'></i></a>
                <a class='framework-block--delete mx-1' data-id='".((int)$document['id'])."'><i class='fa fa-trash'></i></a></div>";
        $filtered_documents[] = $document;
    }

    // If there're documents filtered out
    if(count($filterRules) > 0 && count($filtered_documents) != count($documents)) {
        // remove the parents to make every element a 'root' element to make sure they're properly displayed
        $filtered_documents = array_map(function($n) {
            $n['parent'] = 0;
            return $n;
        }, $filtered_documents);
    }

    $results = array();
    $count = 0;
    makeTree($filtered_documents, 0, $results, $count);
    if(isset($results['children'][0])){
        $results['children'][0]['totalCount'] = $count;
    }
    return isset($results['children']) ? $results['children'] : [];
}

/************************************
 * FUNCTION: GET FRAMEWORK CONTROLS *
 ************************************/
function get_framework_controls_long_name($control_ids=false)
{
    // Open the database connection
    $db = db_open();
    $sql = "
        SELECT t1.long_name
        FROM `framework_controls` t1 
            LEFT JOIN `control_class` t2 on t1.control_class=t2.value
            LEFT JOIN `control_priority` t3 on t1.control_priority=t3.value
            LEFT JOIN `family` t4 on t1.family=t4.value
            LEFT JOIN `control_phase` t5 on t1.control_phase=t5.value
            LEFT JOIN `user` t6 on t1.control_owner=t6.value
        WHERE
            t1.deleted=0
    ";
    if($control_ids !== false)
    {
        $sql .= " AND FIND_IN_SET(t1.id, '{$control_ids}') ";
    }
    $stmt = $db->prepare($sql);
    $stmt->execute();
    
    // Get the list in the array
    $controls = $stmt->fetchAll();

    // For each $control
    foreach ($controls as $key => $control)
    {
        $long_name = $control;
    }

    // Close the database connection
    db_close($db);

    return $long_name;
}

function display_expandable_framework_names($framework_names_in, $cutoff) {

    global $lang, $escaper;

    $framework_names_in = $escaper->escapeHtml($framework_names_in);
    
    $framework_names = explode(",", $framework_names_in);
    if (count($framework_names) <= $cutoff)
        return $framework_names_in;

    $html = "<span>";

    foreach($framework_names as $idx => $name) {
        $html .= "<span" .($idx > $cutoff - 1 ? " class='the_rest' style='display:none'" : "") . ">" . ($idx != 0 ? ", ":"") . $escaper->escapeHtml($name) . "</span>";
    }

    $html .= "<a href='#' onclick=\"$(this).parent().find('.the_rest').toggle();return false;\" class='btn btn-sm the_rest' style='margin-left: 5px;'>" . _lang('ShowXMore', array('x' => count($framework_names) - $cutoff)) . "</a>";
    $html .= "<a href='#' onclick=\"$(this).parent().find('.the_rest').toggle();return false;\" class='btn btn-sm the_rest' style='margin-left: 5px;display:none'>" . htmlspecialchars($lang['ShowLess'] ?? '', ENT_QUOTES, 'UTF-8') . "</a>";

    $html .= "</span>";

    return $html;
}

/********************************
 * FUNCTION: GET EXCEPTION DATA *
 ********************************/
function get_exception($id){

    // Open the database connection
    $db = db_open();

    $sql = "
        SELECT t1.*, t2.version file_version, t2.unique_name, t2.name file_name, t2.size file_size, t1.status as document_exceptions_status
        FROM `document_exceptions` t1 
            LEFT JOIN `compliance_files` t2 ON t1.file_id=t2.id
        WHERE t1.value=:id
    ";

    // Query the database
    $stmt = $db->prepare($sql);
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();

    $exception = $stmt->fetch(PDO::FETCH_ASSOC);

    // Close the database connection
    db_close($db);

    return $exception;
}


/********************************
 * FUNCTION: GET EXCEPTION DATA *
 ********************************/
function get_exception_for_display($id, $type){

    // Open the database connection
    $db = db_open();

    $type_based_sql_parts = [];
    if ($type == 'policy') {
        $type_based_sql_parts[] = 'p.document_name as parent_name';
        $type_based_sql_parts[] = 'left join documents p on de.policy_document_id = p.id';
        $type_based_sql_parts[] = 'p.document_type = \'policies\'';
    } else {
        $type_based_sql_parts[] = 'c.short_name as parent_name';
        $type_based_sql_parts[] = 'left join framework_controls c on de.control_framework_id = c.id';
        $type_based_sql_parts[] = 'c.id is not null';
    }

    $sql = "
        select
            {$type_based_sql_parts[0]},
            de.name,
            o.name as owner,
            de.additional_stakeholders,
            de.associated_risks,
            de.creation_date,
            de.review_frequency,
            de.next_review_date,
            de.approval_date,
            a.name as approver,
            de.description,
            de.justification,
            f.version file_version,
            f.unique_name,
            f.name file_name,
            des.name as document_exceptions_status,
            fr.name as framework_name
        from
            document_exceptions de
            {$type_based_sql_parts[1]}
            left join user o on o.value = de.owner
            left join user a on a.value = de.approver
            left join compliance_files f on de.file_id=f.id
            left join document_exceptions_status des on de.status = des.value
            left join frameworks fr on fr.value = de.framework_id
        where
            {$type_based_sql_parts[2]}
            and de.value = :id;";

    // Query the database
    $stmt = $db->prepare($sql);
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();

    $exception = $stmt->fetch(PDO::FETCH_ASSOC);

    // Close the database connection
    db_close($db);

    return $exception;
}


/***********************************************
 * FUNCTION: GET EXCEPTION DATA IN TREE FORMAT *
 ***********************************************/
function get_exceptions_as_treegrid($type){

    global $lang, $escaper;

    // Open the database connection
    $db = db_open();

    $policy_sql_base = "
        select
            p.id as id,
            p.document_name as parent_name,
            'policy' as type,
            de.*,
            des.name as document_exceptions_status
        from document_exceptions de
            left join documents p on de.policy_document_id = p.id
            left join document_exceptions_status des on de.status = des.value
        where
            p.document_type = 'policies'";

    $control_sql_base = "
        select
            c.id as id,
            c.short_name as parent_name,
            'control' as type,
            de.*,
            des.name as document_exceptions_status
        from document_exceptions de
            left join framework_controls c on de.control_framework_id = c.id
            left join document_exceptions_status des on de.status = des.value
        where
            c.id is not null";

    if(team_separation_extra()){
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
        $where = get_user_teams_query_for_documents("p", false);
    } else $where = " 1";

    $policy_sql_base .= " AND ".$where;

    if ($type == 'policy') {
        $sql = "{$policy_sql_base} and de.approved = 1 order by p.document_name, de.name;";
    } elseif ($type == 'control') {
        $sql = "{$control_sql_base} and de.approved = 1 order by c.short_name, de.name;";
    } else {
        $sql = "select * from ({$policy_sql_base} union all {$control_sql_base}) u where u.approved = 0 order by u.parent_name, u.name;";
    }

    // Query the database
    $stmt = $db->prepare($sql);

    $stmt->execute();

    $exceptions = $stmt->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

    // Close the database connection
    db_close($db);

    $exception_tree = [];

    $update = check_permission_exception('update');
    $approve = check_permission_exception('approve');
    $delete = check_permission_exception('delete');

    foreach($exceptions as $id => $group){
        $branch = [];

        $all_approved = true;
        $branch_type = false;
        foreach($group as $row){
            $parent_name = $row['parent_name'];
            $row['children'] = [];

            $row['name'] = "<span class='exception-name'><a class='text-info' href='#' data-id='".((int)$row['value'])."' data-type='{$row['type']}'>{$escaper->escapeHtml($row['name'])}</a></span>";
            $row['status'] = $escaper->escapeHtml($row['document_exceptions_status']);

            if ($type === "unapproved" && $approve)
                $approve_action = "<a class='exception--approve' data-id='".((int)$row['value'])."' data-type='{$row['type']}'><i class='fa fa-check'></i></a>&nbsp;&nbsp;&nbsp;";
            else $approve_action = "";

            if ($update)
                $updateAction = "<a class='exception--edit' data-id='".((int)$row['value'])."' data-type='{$row['type']}'><i class='fa fa-edit'></i></a>&nbsp;&nbsp;&nbsp;";
            else $updateAction = "";

            if ($delete)
                $deleteAction = "<a class='exception--delete' data-id='".((int)$row['value'])."' data-type='{$row['type']}' data-approved='" . ($row['approved'] ? 'true' : 'false') . "'><i class='fa fa-trash'></i></a>";
            else $deleteAction = "";

            $row['actions'] = "<div class='text-center'>{$approve_action}{$updateAction}{$deleteAction}</div>";

            if (!$branch_type)
                $branch_type = $row['type'];

            $all_approved &= $row['approved'];
            $branch[] = $row;
        }
        if ($delete)
            $parentAction = "<div class='text-center'><a class='exception-batch--delete' data-id='".((int)$id)."' data-type='{$branch_type}' data-all-approved='" . ($all_approved ? 'true' : 'false') . "' data-approved='" . ($type !== "unapproved" ? 'true' : 'false') . "'><i class='fa fa-trash'></i></a></div>";
        else $parentAction = "";

        $exception_tree[] = array('value' => $type . "-" . $id, 'name' => $escaper->escapeHtml($parent_name) . " (" . count($branch) . ")", 'children' => $branch, 'actions' => $parentAction);
    }

    return $exception_tree;
}

/********************************
 * FUNCTION: GET EXCEPTION TABS *
 ********************************/
function get_exception_tabs($type)
{
    global $lang, $escaper;

    echo "
        <table id='exception-table-{$type}' class='easyui-treegrid exception-table'>
            <thead>
                <th data-options=\"field:'name'\" width='25%'>".$escaper->escapeHtml($lang[ucfirst ($type) . "ExceptionName"])."</th>
                <th data-options=\"field:'status'\" width='8%'>".$escaper->escapeHtml($lang['Status'])."</th>
                <th data-options=\"field:'description'\" width='25%'>".$escaper->escapeHtml($lang['Description'])."</th>
                <th data-options=\"field:'justification'\" width='24%'>".$escaper->escapeHtml($lang['Justification'])."</th>
                <th data-options=\"field:'next_review_date', align: 'center'\" width='10%'>".$escaper->escapeHtml($lang['NextReviewDate'])."</th>
                <th data-options=\"field:'actions'\" width='8%'>".$escaper->escapeHtml($lang['Actions'])."</th>
            </thead>
        </table>
    ";
}

function create_exception($name, $status, $policy, $framework, $control, $owner, $additional_stakeholders, $creation_date, $review_frequency, $next_review_date, $approval_date, $approver, $approved, $description, $justification, $associated_risks) {

    $db = db_open();

    // Create an exception
    $stmt = $db->prepare("
        INSERT INTO
            `document_exceptions` (
                `name`,
                `policy_document_id`,
                `framework_id`,
                `control_framework_id`,
                `owner`,
                `additional_stakeholders`,
                `creation_date`,
                `review_frequency`,
                `next_review_date`,
                `approval_date`,
                `approver`,
                `approved`,
                `description`,
                `justification`,
                `associated_risks`,
                `status`
            )
        VALUES (
            :name,
            :policy_document_id,
            :framework_id,
            :control_framework_id,
            :owner,
            :additional_stakeholders,
            :creation_date,
            :review_frequency,
            :next_review_date,
            :approval_date,
            :approver,
            :approved,
            :description,
            :justification,
            :associated_risks,
            :status
        );"
    );

    $stmt->bindParam(":name", $name, PDO::PARAM_STR);
    $stmt->bindParam(":policy_document_id", $policy, PDO::PARAM_INT);
    $stmt->bindParam(":framework_id", $framework, PDO::PARAM_INT);
    $stmt->bindParam(":control_framework_id", $control, PDO::PARAM_INT);
    $stmt->bindParam(":owner", $owner, PDO::PARAM_INT);
    $stmt->bindParam(":additional_stakeholders", $additional_stakeholders, PDO::PARAM_STR);
    $stmt->bindParam(":creation_date", $creation_date, PDO::PARAM_STR);
    $stmt->bindParam(":review_frequency", $review_frequency, PDO::PARAM_INT);
    $stmt->bindParam(":next_review_date", $next_review_date, PDO::PARAM_STR);
    $stmt->bindParam(":approval_date", $approval_date, PDO::PARAM_STR);
    $stmt->bindParam(":approver", $approver, PDO::PARAM_INT);
    $stmt->bindParam(":approved", $approved, PDO::PARAM_INT);
    $stmt->bindParam(":description", $description, PDO::PARAM_STR);
    $stmt->bindParam(":justification", $justification, PDO::PARAM_STR);
    $stmt->bindParam(":associated_risks", $associated_risks, PDO::PARAM_STR);
    $stmt->bindParam(":status", $status, PDO::PARAM_INT);
    $stmt->execute();

    $id = $db->lastInsertId();

    // Close the database connection
    db_close($db);

    write_log($id, $_SESSION['uid'], _lang('ExceptionAuditLogCreate', array('exception_name' => $name, 'user' => $_SESSION['user']), false), 'exception');


    // If submitted files are existing, save files
    if(!empty($_FILES['file'])){
        $files = $_FILES['file'];
        list($status, $file_ids, $errors) = upload_compliance_files($id, "exceptions", $files);
        if($file_ids){
            $file_id = $file_ids[0];
        }
    }
    // Check if error was happen in uploading files
    if(!empty($errors))
    {
        // Delete added document if failed to upload a document file
        delete_exception($id);
        $errors = array_unique($errors);
        foreach ($errors as $error) {
            set_alert(true, "bad", $error);
        }
        return false;
    }elseif(!empty($file_id)){
        $stmt = $db->prepare("UPDATE `document_exceptions` SET file_id=:file_id WHERE value=:id");
        $stmt->bindParam(":file_id", $file_id, PDO::PARAM_INT);
        $stmt->bindParam(":id", $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    return $id;
}

function update_exception($name, $status, $policy, $framework, $control, $owner, $additional_stakeholders, $creation_date, $review_frequency, $next_review_date, $approval_date, $approver, $approved, $description, $justification, $associated_risks, $id) {


    $original = getExceptionForChangeChecking($id);

    $db = db_open();

    // Create an exception
    $stmt = $db->prepare("
        UPDATE
            `document_exceptions` SET
                `name` = :name,
                `policy_document_id` = :policy_document_id,
                `framework_id` = :framework_id,
                `control_framework_id` = :control_framework_id,
                `owner` = :owner,
                `additional_stakeholders` = :additional_stakeholders,
                `creation_date` = :creation_date,
                `review_frequency` = :review_frequency,
                `next_review_date` = :next_review_date,
                `approval_date` = :approval_date,
                `approver` = :approver,
                `approved` = :approved,
                `description` = :description,
                `justification` = :justification,
                `associated_risks` = :associated_risks,
                `status` = :status
        WHERE `value` = :id;"
    );

    $stmt->bindParam(":name", $name, PDO::PARAM_STR);
    $stmt->bindParam(":policy_document_id", $policy, PDO::PARAM_INT);
    $stmt->bindParam(":framework_id", $framework, PDO::PARAM_INT);
    $stmt->bindParam(":control_framework_id", $control, PDO::PARAM_INT);
    $stmt->bindParam(":owner", $owner, PDO::PARAM_INT);
    $stmt->bindParam(":additional_stakeholders", $additional_stakeholders, PDO::PARAM_STR);
    $stmt->bindParam(":creation_date", $creation_date, PDO::PARAM_STR);
    $stmt->bindParam(":review_frequency", $review_frequency, PDO::PARAM_INT);
    $stmt->bindParam(":next_review_date", $next_review_date, PDO::PARAM_STR);
    $stmt->bindParam(":approval_date", $approval_date, PDO::PARAM_STR);
    $stmt->bindParam(":approver", $approver, PDO::PARAM_INT);
    $stmt->bindParam(":approved", $approved, PDO::PARAM_INT);
    $stmt->bindParam(":description", $description, PDO::PARAM_STR);
    $stmt->bindParam(":justification", $justification, PDO::PARAM_STR);
    $stmt->bindParam(":associated_risks", $associated_risks, PDO::PARAM_STR);
    $stmt->bindParam(":status", $status, PDO::PARAM_INT);
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();

    // Close the database connection
    db_close($db);

    $updated = getExceptionForChangeChecking($id);

    $changes = getChangesInException($original, $updated);

    if (!empty($changes)) {
        write_log($id, $_SESSION['uid'], _lang('ExceptionAuditLogUpdate', array('exception_name' => $name, 'user' => $_SESSION['user'], 'changes' => implode(', ', $changes)), false), 'exception');
    }

    // If submitted files are existing, save files
    if(!empty($_FILES['file'])){
        $exception = get_exception($id);
        $version = $exception['file_version'] + 1;
        $files = $_FILES['file'];
        list($status, $file_ids, $errors) = upload_compliance_files($id, "exceptions", $files, $version);
        if($file_ids){
            $file_id = $file_ids[0];
        }
    }

    // Check if error was happen in uploading files
    if(!empty($errors))
    {
        $errors = array_unique($errors);
        foreach ($errors as $error) {
            set_alert(true, "bad", $error);
        }
        return false;
    }elseif(!empty($file_id)){
        $stmt = $db->prepare("UPDATE `document_exceptions` SET file_id=:file_id WHERE value=:id");
        $stmt->bindParam(":file_id", $file_id, PDO::PARAM_INT);
        $stmt->bindParam(":id", $id, PDO::PARAM_INT);
        $stmt->execute();
    }
    return true;
}

function getExceptionForChangeChecking($id) {
    $db = db_open();

    $sql = "
        select
            (CASE
                WHEN de.policy_document_id > 0 THEN (select p.document_name from documents p where de.policy_document_id = p.id)
                WHEN de.control_framework_id > 0 THEN (select c.short_name from framework_controls c where de.control_framework_id = c.id)
            END)  as parent_name,
            de.name,
            o.name as owner,
            de.additional_stakeholders,
            de.creation_date,
            de.review_frequency,
            de.next_review_date,
            de.approval_date,
            a.name as approver,
            de.description,
            de.justification
        from
            document_exceptions de
            left join user o on o.value = de.owner
            left join user a on a.value = de.approver
        where
            de.value=:id;";

    // Query the database
    $stmt = $db->prepare($sql);
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();

    $exception = $stmt->fetch(PDO::FETCH_ASSOC);

    $exception['additional_stakeholders'] = get_stakeholder_names($exception['additional_stakeholders'], 999);
    $exception['creation_date'] = format_date($exception['creation_date']);
    $exception['next_review_date'] = format_date($exception['next_review_date']);
    $exception['approval_date'] = format_date($exception['approval_date']);

    foreach($exception as $key => $value) {
        if (strlen($value ?? '') == 0)
            $exception[$key] = "";
    }

    return $exception;

    // Close the database connection
    db_close($db);
}

function getChangesInException($original, $updated) {
    $changes = [];
    foreach($original as $key => $value) {
        if ($value !== $updated[$key]) {
            $changes[] = _lang('ExceptionAuditLogUpdateChange', array('key' => $key, 'value' => $value, 'new_value' => $updated[$key]), false);
        }
    }
    return $changes;
}

function approve_exception($id) {

    $db = db_open();

    $stmt = $db->prepare("select name, value, next_review_date, review_frequency from `document_exceptions` where `value`=:id;");
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();

    $approved_exception = $stmt->fetch();

    $approver = (int)$_SESSION['uid'];

    // Calculate next review date: today's date + review_frequency
    $today = time();
    $next_review_date = strtotime("+{$approved_exception['review_frequency']} day", $today);
    $next_review_date = date("Y-m-d", $next_review_date);
    
    // approve the exception
    $stmt = $db->prepare("UPDATE `document_exceptions` SET `approved`=1, `approval_date`=CURDATE(), `approver`=:approver, `next_review_date`=:next_review_date where `value`=:id;");
    $stmt->bindParam(":approver", $approver, PDO::PARAM_INT);
    $stmt->bindParam(":next_review_date", $next_review_date, PDO::PARAM_STR);
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();

    // Close the database connection
    db_close($db);

    write_log($approved_exception['value'], $_SESSION['uid'], _lang('ExceptionAuditLogApprove', array('exception_name' => $approved_exception['name'], 'user' => $_SESSION['user'])), 'exception');
}

function delete_exception($id) {

    $db = db_open();

    $stmt = $db->prepare("select name, value from `document_exceptions` where `value`=:id;");
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();

    $deleted_exception = $stmt->fetch();

    $stmt = $db->prepare("DELETE FROM compliance_files WHERE ref_id=:document_id AND ref_type='exceptions'; ");
    $stmt->bindParam(":document_id", $id, PDO::PARAM_INT);
    $stmt->execute();

    // Delete the exception
    $stmt = $db->prepare("DELETE from `document_exceptions` where `value`=:id;");
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->execute();

    // Close the database connection
    db_close($db);

    write_log($deleted_exception['value'], $_SESSION['uid'], _lang('ExceptionAuditLogDelete', array('exception_name' => $deleted_exception['name'], 'user' => $_SESSION['user'])), 'exception');
}

function batch_delete_exception($id, $type, $approved) {

    $db = db_open();

    $where_clause = "`approved` = :approved and `" . ($type == 'policy' ? 'policy_document_id' : 'control_framework_id') . "`=:id";

    // get the ids for audit logs
    $stmt = $db->prepare("select name, value from `document_exceptions` where {$where_clause};");
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->bindParam(":approved", $approved, PDO::PARAM_INT);
    $stmt->execute();

    $deleted_exceptions = $stmt->fetchAll();

    // Delete the exceptions
    $stmt = $db->prepare("DELETE from `document_exceptions` where {$where_clause};");
    $stmt->bindParam(":id", $id, PDO::PARAM_INT);
    $stmt->bindParam(":approved", $approved, PDO::PARAM_INT);
    $stmt->execute();

    // Close the database connection
    db_close($db);

    $user = $_SESSION['user'];
    foreach($deleted_exceptions as $deleted_exception) {
        write_log($deleted_exception['value'], $_SESSION['uid'], _lang('ExceptionAuditLogDelete', array('exception_name' => $deleted_exception['name'], 'user' => $user)), 'exception');
    }
}

function get_exceptions_audit_log($days){

    $db = db_open();

    $stmt = $db->prepare("SELECT timestamp, message FROM audit_log WHERE (`timestamp` > CURDATE()-INTERVAL :days DAY) AND log_type='exception' ORDER BY timestamp DESC");
    $stmt->bindParam(":days", $days, PDO::PARAM_INT);

    $stmt->execute();

    $logs = $stmt->fetchAll();

    db_close($db);

    return $logs;
}

/***************************************
 * FUNCTION: SAVE CONTROL TO FRAMEWORK *
 ***************************************/
function save_control_to_frameworks($control_id, $map_frameworks)
{
    // Open the database connection
    $db = db_open();

    // Delete all current control framework relations
    $stmt = $db->prepare("DELETE FROM `framework_control_mappings` WHERE control_id=:control_id;");
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach($map_frameworks as $row){
        $framework_id = $row[0];
        $reference_name = $row[1];
        if(!get_exist_mapping_control_framework($control_id, $framework_id)){
            $stmt = $db->prepare("INSERT INTO `framework_control_mappings`(control_id, framework, reference_name) VALUES (:control_id, :framework_id, :reference_name)");
            $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
            $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
            $stmt->bindParam(":reference_name", $reference_name, PDO::PARAM_STR);
            $stmt->execute();
        }
    }
    // Close the database connection
    db_close($db);  
}
/*********************************************
 * FUNCTION: SAVE CONTROL TO FRAMEWORK BY ID *
 *********************************************/
function save_control_to_framework_by_ids($control_id, $framework_ids)
{
    // Open the database connection
    $db = db_open();

    // Delete all current control framework relations
    $stmt = $db->prepare("DELETE FROM `framework_control_mappings` WHERE control_id=:control_id;");
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
    $stmt->execute();

    if($framework_ids)
    {
        // If framework_ids is not array, make it array value
        if(!is_array($framework_ids))
        {
            $framework_ids = explode(",", $framework_ids);
        }
        $control = get_framework_control($control_id);
        $reference_name = isset($control['control_number'])?$control['control_number']:"";

        $inserted = false;
        $insert_query = "INSERT INTO `framework_control_mappings` (control_id, framework, reference_name) VALUES ";
        foreach($framework_ids as $framework_id)
        {
            $framework_id = (int)$framework_id;
            if($framework_id && !get_exist_mapping_control_framework($control_id, $framework_id))
            {
                $inserted = true;
                $insert_query .= "(:control_id, {$framework_id}, :reference_name),";
                write_debug_log("Adding SimpleRisk control id \"" . $control_id . "\" to framework id \"" . $framework_id . "\".");
            }
        }
        $insert_query = trim($insert_query, ",");

        if($inserted)
        {
            $stmt = $db->prepare($insert_query);
            $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
            $stmt->bindParam(":reference_name", $reference_name, PDO::PARAM_STR);
            $stmt->execute();
        }

    }

    // Close the database connection
    db_close($db);  
}

function add_control_to_framework($control_id, $framework_id, $reference_name=null)
{
    if($framework_id > 0 && $control_id > 0)
    {
        // Open the database connection
        $db = db_open();

        // Delete all current control framework relations
        $stmt = $db->prepare("DELETE FROM `framework_control_mappings` WHERE control_id=:control_id AND framework=:framework_id AND reference_name=:reference_name;");
        $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
        $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
        $stmt->bindParam(":reference_name", $reference_name, PDO::PARAM_STR);
        $stmt->execute();
        
        $control = get_framework_control($control_id);

        // If there wasn't a reference name
        if ($reference_name === null)
        {
            // Set the control number
            $control_number = isset($control['control_number'])?$control['control_number']:"";
        }
        else $control_number = $reference_name;
        if(!get_exist_mapping_control_framework($control_id, $framework_id)){
            $stmt = $db->prepare("INSERT INTO `framework_control_mappings`(control_id, framework, reference_name) VALUES (:control_id, :framework_id, :control_number); ");
            $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
            $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
            $stmt->bindParam(":control_number", $control_number, PDO::PARAM_STR);
            $stmt->execute();
        }

        write_debug_log("Adding SimpleRisk control id \"" . $control_id . "\" to framework id \"" . $framework_id . "\".");

        // Close the database connection
        db_close($db);  
    }
}

/********************************************
 * FUNCTION: REMOVE FRAMEWORK FROM CONTROLS *
 ********************************************/
/*function remove_framework_from_controls($framework_id)
{
    // Open the database connection
    $db = db_open();

    write_debug_log("Removing SimpleRisk framework id \"" . $framework_id . "\" from existing controls.");

    // Remove the framework_id value from the control
    $stmt = $db->prepare("
        UPDATE
          framework_controls
        SET
          framework_ids = TRIM(
            BOTH ','
            FROM
              REPLACE(
                REPLACE(
                  CONCAT(',', REPLACE(framework_ids, ',', ',,'), ','),
                          CONCAT(',', :framework_id, ','),
                  ''
                ),
                ',,',
                ','
              )
          )
        WHERE
          FIND_IN_SET(:framework_id, framework_ids)
    ");
    $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
    $stmt->execute();

        // Close the database connection
        db_close($db);
}*/
function remove_framework_from_controls($framework_id)
{
    // Open the database connection
    $db = db_open();

    $framework_id = (int)$framework_id;
    $stmt = $db->prepare("DELETE FROM `framework_control_mappings` WHERE framework=:framework_id;");
    $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
    $stmt->execute();
    write_debug_log("Removing SimpleRisk framework id \"" . $framework_id . "\" from existing controls.");

    // Close the database connection
    db_close($db);
}
/********************************************
 * FUNCTION: GET FRAMEWORKS BY IDs *
 ********************************************/
function get_frameworks_by_ids($framework_ids)
{
    // Open the database connection
    $db = db_open();
    // Query the database
    $stmt = $db->prepare("SELECT * FROM `frameworks` WHERE FIND_IN_SET(`value`,:framework_ids)");
    $stmt->bindParam(":framework_ids", $framework_ids, PDO::PARAM_STR);

    $stmt->execute();
    $frameworks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Close the database connection
    db_close($db);
    foreach($frameworks as &$framework){
        // Try to decrypt the framework name
        $framework['name'] = try_decrypt($framework['name']);
        
        // Try to decrypt the framework description
        $framework['description'] = try_decrypt($framework['description']);
    }
    return $frameworks;
}

/********************************************
 * FUNCTION: GET MAPPING CONTROL FRAMEWORKS *
 ********************************************/
function get_mapping_control_frameworks($control_id) {

    // Open the database connection
    $db = db_open();
    $sql = "
        SELECT 
            t1.*,
            t2.name framework_name, 
            t2.description framework_description 
        FROM 
            `framework_control_mappings` t1
        LEFT JOIN `frameworks` t2 ON t1.framework = t2.value
        WHERE t1.control_id = :control_id 
    ";

    $stmt = $db->prepare($sql);
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $frameworks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // decrypt data
    foreach ($frameworks as &$framework) {

        // Try to decrypt the framework name
        $framework['framework_name'] = try_decrypt($framework['framework_name']);
        
        // Try to decrypt the framework description
        $framework['framework_description'] = try_decrypt($framework['framework_description']);

    }

    // Close the database connection
    db_close($db);

    return $frameworks;

}

/**
 * OPT-04: Batch version of get_mapping_control_frameworks() for a page of control IDs.
 *
 * @param array<int, int> $control_ids
 * @return array<int, array<int, array<string, mixed>>>
 */
function get_mapping_control_frameworks_batch(array $control_ids): array
{
    $ids = [];
    foreach ($control_ids as $cid) {
        $iv = (int) $cid;
        if ($iv > 0) {
            $ids[$iv] = $iv;
        }
    }
    $grouped = [];
    foreach ($ids as $cid) {
        $grouped[$cid] = [];
    }
    if (empty($ids)) {
        return $grouped;
    }

    $idListSql = implode(',', array_values($ids));
    $db = db_open();
    $stmt = $db->query("
        SELECT
            t1.*,
            t2.name AS framework_name,
            t2.description AS framework_description
        FROM `framework_control_mappings` t1
        LEFT JOIN `frameworks` t2 ON t1.framework = t2.value
        WHERE t1.control_id IN ({$idListSql})
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if (!isset($grouped[$cid])) {
            continue;
        }
        $row['framework_name'] = try_decrypt($row['framework_name']);
        $row['framework_description'] = try_decrypt($row['framework_description']);
        $grouped[$cid][] = $row;
    }

    return $grouped;
}

/**
 * OPT-04: Load control_type value => name lookup map once per page (replaces N FIND_IN_SET queries).
 *
 * @return array<int, string>
 */
function get_control_type_name_map(): array
{
    $db = db_open();
    $rows = $db->query("SELECT value, name FROM `control_type`")->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $map = [];
    foreach ($rows as $row) {
        $map[(int) $row['value']] = (string) ($row['name'] ?? '');
    }
    return $map;
}
/*************************************************
 * FUNCTION: GET EXIST MAPPING CONTROL FRAMEWORK *
 *************************************************/
function get_exist_mapping_control_framework($control_id, $framework_id)
{
    // Open the database connection
    $db = db_open();
    $sql = "SELECT * FROM `framework_control_mappings`  WHERE control_id = :control_id AND framework=:framework_id;";

    $stmt = $db->prepare($sql);
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);
    $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
    $stmt->execute();
    $mappings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    db_close($db);
    return $mappings;
}

/******************************
 * FUNCTION: GET CONTROL GAPS *
 ******************************/
function get_control_gaps($framework_id = null, $maturity = "all_maturity", $order_field=false, $order_dir=false)
{
    // Open the database connection
    $db = db_open();

    $sql = "
        SELECT m.reference_name as control_number, t1.short_name, t2.name control_class_name, t3.name control_phase_name, t5.name family_short_name, t7.name control_maturity_name, t8.name desired_maturity_name, t1.control_maturity, t1.desired_maturity
        FROM `framework_controls` t1 
            LEFT JOIN `control_class` t2 on t1.control_class=t2.value
            LEFT JOIN `control_phase` t3 on t1.control_phase=t3.value
            LEFT JOIN `family` t5 on t1.family=t5.value
            LEFT JOIN `control_maturity` t7 on t1.control_maturity=t7.value
            LEFT JOIN `control_maturity` t8 on t1.desired_maturity=t8.value
            LEFT JOIN `framework_control_mappings` m on t1.id=m.control_id
    ";

    // Change the query based on the requested maturity
    switch($maturity)
    {
        case "below_maturity":
            $sql .= " WHERE t1.deleted=0 AND t1.control_maturity < t1.desired_maturity AND m.framework=:framework_id";
            break;
        case "at_maturity":
            $sql .= " WHERE t1.deleted=0 AND t1.control_maturity = t1.desired_maturity AND m.framework=:framework_id";
            break;
        case "above_maturity":
            $sql .= " WHERE t1.deleted=0 AND t1.control_maturity > t1.desired_maturity AND m.framework=:framework_id";
            break;
        default:
            $sql .= " WHERE t1.deleted=0 AND m.framework=:framework_id";
            break;
    }

    switch($order_field)
    {
        case "control_number";
            $sql .= " ORDER BY control_number {$order_dir} ";
        break;
        case "associated_frameworks";
            // If encryption extra is disabled, sort by query
            if(!encryption_extra())
            {
                $sql .= " ORDER BY framework_names {$order_dir} ";
            }
        break;
        case "control_family";
            $sql .= " ORDER BY t5.name {$order_dir} ";
        break;
        case "control_phase";
            $sql .= " ORDER BY t3.name {$order_dir} ";
        break;
        case "control_current_maturity";
            $sql .= " ORDER BY t7.name {$order_dir} ";
        break;
        case "control_desired_maturity";
            $sql .= " ORDER BY t8.name {$order_dir} ";
        break;
    }
    $sql .= ";";

    $stmt = $db->prepare($sql);
    $stmt->bindParam(":framework_id", $framework_id, PDO::PARAM_INT);
    $stmt->execute();

    $control_gaps = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // closed the database connection
    db_close($db);

    return $control_gaps;
}

/****************************************
 * FUNCTION: DISPLAY ADD FRAMEWORK FORM *
 ****************************************/
function display_add_framework() {

    // If the customization extra is enabled, shows fields by asset customization
    if (customization_extra()) {

        // Load the extra
        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

        $active_fields = get_active_fields("framework");
        $inactive_fields = get_inactive_fields("framework");

        display_detail_framework_fields_add($active_fields);
        display_detail_framework_fields_add($inactive_fields);

    // If the customization extra is disabled, shows fields by default fields
    } else {

        display_framework_name_edit();

        display_framework_parent_edit();

        display_framework_description_edit();

    }
}

/****************************************************
* FUNCTION: DISPLAY DETAIL FRAMEWORK FIELDS FOR ADD *
*****************************************************/
function display_detail_framework_fields_add($fields) {

    foreach($fields as $field) {

        if($field['is_basic'] == 1) {

            if($field['active'] == 0) {

                $display = false;

            } else {

                $display = true;

            }
            
            switch($field['name']) {
                case 'FrameworkName':
                    display_framework_name_edit($display);
                    break;
                case 'ParentFramework':
                    display_framework_parent_edit($display);
                    break;
                case 'FrameworkDescription':
                    display_framework_description_edit($display);
                    break;
            }

        } else {

            if($field['active'] == 0) {
                continue;
            }
            
            // If customization extra is enabled
            if(customization_extra()) {

                // Include the extra
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                display_custom_field_edit($field, [], "label");
                
            }
        }
    }
}

/***********************************
* FUNCTION: DISPLAY FRAMEWORK NAME *
************************************/
function display_framework_name_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='framework_name'>{$escaper->escapeHtml($lang['FrameworkName'])}<span class='required'>*</span> : </label>
            <input type='text' required name='framework_name' autocomplete='off' maxlength='100' class='form-control' title='{$escaper->escapeHtml($lang['FrameworkName'])}'/>
        </div>
    ";

}

/*************************************
* FUNCTION: DISPLAY FRAMEWORK PARENT *
**************************************/
function display_framework_parent_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='parent'>{$escaper->escapeHtml($lang['ParentFramework'])} : </label>
            <div class='parent_frameworks_container w-100'></div>
        </div>
    ";

}

/*************************************
* FUNCTION: DISPLAY FRAMEWORK PARENT *
**************************************/
function display_framework_description_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group row'" . ($display ? "" : " style='display: none;'") . ">
            <label for='framework_description'>{$escaper->escapeHtml($lang['FrameworkDescription'])} : </label>
            <div class='w-100'>
                <textarea name='framework_description' value='' class='form-control' rows='6' style='width:100%;' title='{$escaper->escapeHtml($lang['FrameworkDescription'])}'></textarea>
            </div>
        </div>
    ";

}

/**************************************
 * FUNCTION: DISPLAY ADD CONTROL FORM *
 **************************************/
/**
 * Layer key for control form tabs (Effectiveness vs Legacy / Advanced).
 */
function control_field_layer(string $field_name): string
{
    switch ($field_name) {
        case 'ControlShortName':
        case 'ControlDescription':
        case 'ControlOwner':
        case 'ControlStatus':
        case 'ControlDesignCE':
        case 'CEDesignPercent':
            return 'effectiveness';
        case 'ControlLongName':
        default:
            return 'legacy';
    }
}

/**
 * @param 'add'|'update' $form_context
 */
function display_control_form_tabs_start(string $form_context = 'add'): void
{
    global $lang, $escaper;

    $suffix = $form_context === 'update' ? 'update' : 'add';
    $tab_effectiveness = $lang['ControlTabEffectiveness'] ?? 'Control/Effectiveness';
    $tab_legacy = $lang['ControlTabLegacy'] ?? 'Legacy / Advanced';

    echo "
        <div class='control-form-layers' data-form-context='{$escaper->escapeHtml($suffix)}'>
            <nav class='nav nav-tabs mb-3 control-layer-tabs' role='tablist'>
                <button type='button' class='nav-link active' id='control-tab-effectiveness-{$suffix}'
                    data-bs-toggle='tab' data-bs-target='#control-pane-effectiveness-{$suffix}'
                    role='tab' aria-controls='control-pane-effectiveness-{$suffix}' aria-selected='true'>
                    {$escaper->escapeHtml($tab_effectiveness)}
                </button>
                <button type='button' class='nav-link' id='control-tab-legacy-{$suffix}'
                    data-bs-toggle='tab' data-bs-target='#control-pane-legacy-{$suffix}'
                    role='tab' aria-controls='control-pane-legacy-{$suffix}' aria-selected='false'>
                    {$escaper->escapeHtml($tab_legacy)}
                </button>
            </nav>
            <div class='tab-content control-layer-tab-content'>
    ";
}

function display_control_form_tabs_end(): void
{
    echo "
            </div>
        </div>
    ";
}

/**
 * @param 'add'|'update' $form_context
 */
function display_control_form_tab_pane_start(string $layer, bool $active, string $form_context = 'add'): void
{
    global $escaper;

    $suffix = $form_context === 'update' ? 'update' : 'add';
    $active_class = $active ? ' show active' : '';
    $pane_id = 'control-pane-' . $layer . '-' . $suffix;

    echo "
                <div class='tab-pane fade{$active_class}' id='{$pane_id}' role='tabpanel'
                    aria-labelledby='control-tab-{$layer}-{$suffix}' tabindex='0'>
    ";
}

function display_control_form_tab_pane_end(): void
{
    echo "
                </div>
    ";
}

function display_control_legacy_layer_notice(): void
{
    global $lang, $escaper;

    $warning = $lang['ControlLegacyNotUsedWarning']
        ?? 'Deprecated — not used in the current CE risk model. Values are kept for audit only.';
    $label = $lang['ControlLegacyDeprecatedLabel'] ?? 'Legacy fields';

    echo "
        <div class='alert alert-secondary py-2 mb-3'>
            <strong>{$escaper->escapeHtml($label)}</strong>
            <div class='small mb-0 mt-1'>{$escaper->escapeHtml($warning)}</div>
        </div>
    ";
}

function display_control_effectiveness_ce_note(): void
{
    global $lang, $escaper;

    $note = $lang['ControlCePerRiskNote']
        ?? 'Operational CE (Likelihood / Impact) and current vs planned status are configured when this control is linked to a risk.';

    echo "
        <div class='alert alert-info py-2 mb-0'>
            <small class='mb-0'>{$escaper->escapeHtml($note)}</small>
        </div>
    ";
}

/**
 * Hybrid DE slider + numeric input (P3.1 calculation layer).
 *
 * @param 'add'|'update' $form_context
 */
function display_control_design_effectiveness_hybrid(string $form_context = 'add', bool $required = true): void
{
    global $lang, $escaper;

    if (!display_control_de_hybrid_active()) {
        return;
    }

    $suffix = $form_context === 'update' ? 'update' : 'add';
    $req_mark = $required ? "<span class='required'>*</span>" : '';
    $req_attr = $required ? ' required' : '';
    $de_label = $lang['DesignEffectiveness'] ?? 'Design Effectiveness (DE)';

    echo "
        <div class='form-group de-hybrid' id='de_hybrid_{$suffix}' data-de-context='{$suffix}'>
            <label for='de_slider_{$suffix}'>{$escaper->escapeHtml($de_label)}{$req_mark} :</label>
            <input type='range' id='de_slider_{$suffix}' class='form-range de-slider-input' data-de-context='{$suffix}'
                min='0' max='1' step='0.01' value='0.50'
                aria-label='{$escaper->escapeHtml($de_label)}' />
            <div class='d-flex align-items-center gap-2 mt-2'>
                <input type='number' id='de_input_{$suffix}' name='design_effectiveness'
                    class='form-control de-numeric-input' data-de-context='{$suffix}'
                    min='0' max='1' step='0.01' value='0.50'{$req_attr}
                    style='max-width: 140px;' />
                <span class='text-muted de-percent-label' id='de_percent_{$suffix}' data-de-context='{$suffix}'>50%</span>
                <span class='badge bg-secondary de-qual-label' id='de_label_{$suffix}' data-de-context='{$suffix}'>
                    {$escaper->escapeHtml($lang['DEModerateDesign'] ?? 'Moderate Design')}
                </span>
            </div>
            <small class='form-text text-muted'>
                {$escaper->escapeHtml($lang['DesignEffectivenessHelp'] ?? '0 = no preventive power; 1 = perfect design. Typical: 0.3–0.8')}
            </small>
            <small class='form-text text-warning d-none de-low-warn' id='de_low_warn_{$suffix}' data-de-context='{$suffix}'>
                {$escaper->escapeHtml($lang['DesignEffectivenessLowWarning'] ?? 'This control has very low design effectiveness.')}
            </small>
        </div>
    ";
}

/**
 * Optional advanced DE (L/I) axis overrides — hidden unless toggled.
 *
 * @param 'add'|'update' $form_context
 */
function display_control_de_advanced_section(string $form_context = 'add'): void
{
    global $lang, $escaper;

    if (!function_exists('ce_design_has_split_de_columns') || !ce_design_has_split_de_columns()) {
        return;
    }

    $suffix = $form_context === 'update' ? 'update' : 'add';
    $toggle_label = $lang['DEAdvancedSplitToggle']
        ?? 'Advanced: Separate DE for Likelihood / Impact';
    $label_l = $lang['CEDesignDEL'] ?? 'Design Effectiveness (Likelihood)';
    $label_i = $lang['CEDesignDEI'] ?? 'Design Effectiveness (Impact)';
    $help_l = $lang['CEDesignDELHelp']
        ?? 'Optional override — likelihood axis design effectiveness (0–100%).';
    $help_i = $lang['CEDesignDEIHelp']
        ?? 'Optional override — impact axis design effectiveness (0–100%).';
    $placeholder = $lang['CEDesignPercentPlaceholder'] ?? 'e.g. 70';

    echo "
        <div class='form-group de-advanced-wrap mt-2' id='de_advanced_wrap_{$suffix}' data-de-context='{$suffix}'>
            <div class='form-check mb-2'>
                <input type='checkbox' class='form-check-input de-advanced-toggle' id='de_advanced_toggle_{$suffix}'
                    name='de_advanced' value='1' data-de-context='{$suffix}' />
                <label class='form-check-label' for='de_advanced_toggle_{$suffix}'>
                    {$escaper->escapeHtml($toggle_label)}
                </label>
            </div>
            <div class='de-advanced-fields border rounded p-3 bg-light d-none' id='de_advanced_fields_{$suffix}' data-de-context='{$suffix}'>
                <div class='row'>
                    <div class='col-md-6'>
                        <label for='de_l_{$suffix}'>{$escaper->escapeHtml($label_l)} :</label>
                        <input type='number' name='de_l' id='de_l_{$suffix}' class='form-control de-axis-input'
                            min='0' max='100' step='1' placeholder='{$escaper->escapeHtml($placeholder)}'
                            title='{$escaper->escapeHtml($help_l)}' disabled />
                        <small class='form-text text-muted'>{$escaper->escapeHtml($help_l)}</small>
                    </div>
                    <div class='col-md-6'>
                        <label for='de_i_{$suffix}'>{$escaper->escapeHtml($label_i)} :</label>
                        <input type='number' name='de_i' id='de_i_{$suffix}' class='form-control de-axis-input'
                            min='0' max='100' step='1' placeholder='{$escaper->escapeHtml($placeholder)}'
                            title='{$escaper->escapeHtml($help_i)}' disabled />
                        <small class='form-text text-muted'>{$escaper->escapeHtml($help_i)}</small>
                    </div>
                </div>
            </div>
        </div>
    ";
}

/**
 * Whether the scalar DE hybrid widget is available.
 */
function display_control_de_hybrid_active(): bool
{
    return function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');
}

/**
 * Design Effectiveness (DE) — primary scalar + optional advanced axis overrides.
 *
 * @param 'add'|'update' $form_context
 */
function display_control_effectiveness_de(string $form_context = 'add'): void
{
    if (!display_control_de_hybrid_active()) {
        display_ce_design_percent_edit(true, false);

        return;
    }

    display_control_design_effectiveness_hybrid($form_context, $form_context === 'add');
    display_control_de_advanced_section($form_context);
}

/**
 * Effectiveness tab — core control definition fields used in daily workflow.
 *
 * @param 'add'|'update' $form_context
 */
function display_control_effectiveness_layer(string $form_context = 'add'): void
{
    display_control_name_edit();
    display_control_description_edit();
    display_control_owner_status_row();
    display_control_effectiveness_de($form_context);
}

/**
 * Legacy / Advanced tab — metadata, mappings, and deprecated SimpleRisk fields.
 */
function display_control_legacy_layer(): void
{
    display_control_legacy_layer_notice();
    display_control_longname_edit();
    display_ce_control_group_edit();
    display_control_effectiveness_ce_note();
    display_supplemental_guidance_edit();
    display_mapping_framework_edit();
    display_mapping_asset_edit();
    display_control_class_edit();
    display_control_phase_edit();
    display_control_number_edit2();
    display_control_family_edit();
    display_control_type_edit();
    display_current_maturity_edit();
    display_desired_maturity_edit();
    display_control_mitigation_percent_edit();
    display_control_priority_edit();
}

/**
 * @param 'add'|'update' $form_context
 */
function display_add_control(string $form_context = 'add'): void
{
    if (customization_extra()) {
        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

        $active_fields = get_active_fields('control', '', 1);
        $inactive_fields = get_inactive_fields('control', '', 1);
        $all_fields = array_merge($active_fields, $inactive_fields);

        display_control_form_tabs_start($form_context);

        display_control_form_tab_pane_start('effectiveness', true, $form_context);
        display_detail_control_fields_add($all_fields, 'effectiveness', ['ControlOwner', 'ControlStatus']);
        display_control_owner_status_row();
        display_control_effectiveness_de($form_context);
        display_control_form_tab_pane_end();

        display_control_form_tab_pane_start('legacy', false, $form_context);
        display_control_legacy_layer_notice();
        display_control_effectiveness_ce_note();
        display_detail_control_fields_add($all_fields, 'legacy');
        display_control_form_tab_pane_end();

        display_control_form_tabs_end();
    } else {
        display_control_form_tabs_start($form_context);

        display_control_form_tab_pane_start('effectiveness', true, $form_context);
        display_control_effectiveness_layer($form_context);
        display_control_form_tab_pane_end();

        display_control_form_tab_pane_start('legacy', false, $form_context);
        display_control_legacy_layer();
        display_control_form_tab_pane_end();

        display_control_form_tabs_end();
    }
}

/**************************************************
* FUNCTION: DISPLAY DETAIL CONTROL FIELDS FOR ADD *
***************************************************/
function display_detail_control_fields_add($fields, ?string $layer = null, array $skip = []) {

    foreach ($fields as $field) {

        if ($layer !== null && control_field_layer((string) $field['name']) !== $layer) {
            continue;
        }

        if ($skip !== [] && in_array((string) $field['name'], $skip, true)) {
            continue;
        }

        if ($field['is_basic'] == 1) {
            
            if ($field['active'] == 0) {
                $display = false;
            } else {
                $display = true;
            }
            
            switch ($field['name']) {
                case 'ControlShortName':
                    display_control_name_edit($display);
                    break;
                case 'ControlLongName':
                    display_control_longname_edit($display);
                    break;
                case 'ControlDescription':
                    display_control_description_edit($display);
                    break;
                case 'SupplementalGuidance':
                    display_supplemental_guidance_edit($display);
                    break;
                case 'ControlOwner':
                    display_control_owner_edit($display);
                    break;
                case 'MappedControlFrameworks':
                    display_mapping_framework_edit($display);
                    break;
                case 'MappedAssets':
                    display_mapping_asset_edit($display);
                    break;
                case 'ControlClass':
                    display_control_class_edit($display);
                    break;
                case 'ControlPhase':
                    display_control_phase_edit($display);
                    break;
                case 'ControlNumber':
                    display_control_number_edit2($display);
                    break;
                case 'CurrentControlMaturity':
                    display_current_maturity_edit($display);
                    break;
                case 'ControlDesignCE':
                case 'CEDesignPercent':
                    if (!function_exists('ce_design_split_form_enabled')) {
                        require_once realpath(__DIR__ . '/ce_design_operating.php');
                    }
                    if (ce_design_split_form_enabled()) {
                        display_ce_design_percent_edit($display);
                    } elseif (!display_control_de_hybrid_active()) {
                        display_ce_design_percent_edit($display);
                    }
                    break;
                case 'ControlGroup':
                case 'CEControlGroup':
                    display_ce_control_group_edit($display);
                    break;
                case 'DesiredControlMaturity':
                    display_desired_maturity_edit($display);
                    break;
                case 'ControlPriority':
                    display_control_priority_edit($display);
                    break;
                case 'ControlFamily':
                    display_control_family_edit($display);
                    break;
                case 'ControlType':
                    display_control_type_edit($display);
                    break;
                case 'ControlStatus':
                    display_control_status_edit($display);
                    break;
                case 'MitigationPercent':
                    display_control_mitigation_percent_edit($display);
                    break;
            }

        } else {

            if ($field['active'] == 0) {
                continue;
            }
            
            // If customization extra is enabled
            if(customization_extra()) {

                // Include the extra
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                display_custom_field_edit($field, [], "label");

            }
        }
    }
}

/*********************************
* FUNCTION: DISPLAY CONTROL NAME *
**********************************/
function display_control_name_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='short_name'>{$escaper->escapeHtml($lang['ControlShortName'])}<span class='required'>*</span> : </label>
            <input type='text' name='short_name' value='' class='form-control' maxlength='100' required title='{$escaper->escapeHtml($lang['ControlShortName'])}'>
        </div>
    ";

}

/**************************************
* FUNCTION: DISPLAY CONTROL LONG NAME *
***************************************/
function display_control_longname_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='long_name'>{$escaper->escapeHtml($lang['ControlLongName'])} : </label>
            <input type='text' name='long_name' value='' class='form-control' maxlength='65500' title='{$escaper->escapeHtml($lang['ControlLongName'])}'>
        </div>
    ";

}

/****************************************
* FUNCTION: DISPLAY CONTROL DESCRIPTION *
*****************************************/
function display_control_description_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='description'>{$escaper->escapeHtml($lang['ControlDescription'])}<span class='required'>*</span> : </label>
            <textarea name='description' value='' class='form-control' rows='6' style='width:100%;' maxlength='65500' aria-required='true' title='{$escaper->escapeHtml($lang['ControlDescription'])}'></textarea>
        </div>
    ";

}

/******************************************
* FUNCTION: DISPLAY SUPPLEMENTAL GUIDANCE *
*******************************************/
function display_supplemental_guidance_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='supplemental_guidance'>{$escaper->escapeHtml($lang['SupplementalGuidance'])} : </label>
            <textarea name='supplemental_guidance' value='' class='form-control' rows='6' style='width:100%;' title='{$escaper->escapeHtml($lang['SupplementalGuidance'])}'></textarea>
        </div>
    ";

}

/**********************************
* FUNCTION: DISPLAY CONTROL OWNER *
***********************************/
function display_control_owner_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='control_owner'>{$escaper->escapeHtml($lang['ControlOwner'])}<span class='required'>*</span> : </label>" . 
            create_dropdown("enabled_users", NULL, "control_owner", false, false, true, "required aria-required='true' title='{$escaper->escapeHtml($lang['ControlOwner'])}'") . "
        </div>
    ";

}

/**
 * Control owner + status on one row (Effectiveness tab).
 */
function display_control_owner_status_row($display = true): void
{
    global $lang, $escaper;

    $hidden = $display ? '' : " style='display: none;'";

    echo "
        <div class='form-group control-owner-status-row'{$hidden}>
            <div class='row'>
                <div class='col-md-6'>
                    <label for='control_owner'>{$escaper->escapeHtml($lang['ControlOwner'])}<span class='required'>*</span> : </label>" .
                    create_dropdown('enabled_users', NULL, 'control_owner', false, false, true, "required aria-required='true' title='{$escaper->escapeHtml($lang['ControlOwner'])}'") . "
                </div>
                <div class='col-md-6'>
                    <label for='control_status'>{$escaper->escapeHtml($lang['ControlStatus'])} : </label>
                    <select name='control_status' id='control_status' class='form-select' title='{$escaper->escapeHtml($lang['ControlStatus'])}'>
                        <option value='1'>{$escaper->escapeHtml($lang['Pass'])}</option>
                        <option value='0'>{$escaper->escapeHtml($lang['Fail'])}</option>
                    </select>
                </div>
            </div>
        </div>
    ";
}

/**********************************************
* FUNCTION: DISPLAY CONTROL MAPPING FRAMEWORK *
***********************************************/
function display_mapping_framework_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <div class='row align-items-center'>
                <label class='col-10 col-form-label' for=''>{$escaper->escapeHtml($lang['MappedControlFrameworks'])} : </label>
                <div class='col-2 text-end col-form-label'>
                    <a href='javascript:void(0);' class='btn btn-primary btn-sm control-block--add-mapping'>{$escaper->escapeHtml($lang['AddMapping'])}</a>
                </div>
            </div>
            <div class='bg-light border p-3'>
                <table width='100%' class='table table-bordered mapping_framework_table mb-0'>
                    <thead>
                        <tr>
                            <th width='60%'>{$escaper->escapeHtml($lang['Framework'])}<span class='mapping-framework-required-mark required d-none'>*</span></th>
                            <th width='35%'>{$escaper->escapeHtml($lang['Control'])}<span class='mapping-framework-required-mark required d-none'>*</span></th>
                            <th>{$escaper->escapeHtml($lang['Actions'])}</th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
        </div>
    ";

}

/******************************************
* FUNCTION: DISPLAY CONTROL MAPPING ASEET *
*******************************************/
function display_mapping_asset_edit($display = true) {
    
    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <div class='row text-align-center'>
                <label class='col-10 col-form-label' for=''>{$escaper->escapeHtml($lang['MappedAssets'])} : </label>
                <div class='col-2 text-end col-form-label'>
                    <a href='javascript:void(0);' class='btn btn-primary btn-sm control-block--add-asset'>{$escaper->escapeHtml($lang['AddMapping'])}</a>
                </div>
            </div>
            <div class='bg-light border p-3'>
                <table width='100%' class='table table-bordered mapping_asset_table mb-0'>
                    <thead>
                        <tr>
                            <th width='25%'>{$escaper->escapeHtml($lang['CurrentMaturity'])}<span class='mapping-asset-required-mark required d-none'>*</span></th>
                            <th width='70%'>{$escaper->escapeHtml($lang['Asset'])}<span class='mapping-asset-required-mark required d-none'>*</span></th>
                            <th>{$escaper->escapeHtml($lang['Actions'])}</th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
        </div>
    ";

}

/**********************************
* FUNCTION: DISPLAY CONTROL CLASS *
***********************************/
function display_control_class_edit($display = true) {

    global $lang, $escaper;

    $label = $lang['Domain'] ?? 'Domain';

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='control_class'>{$escaper->escapeHtml($label)} : </label>" . 
            create_dropdown("control_class", NULL, "control_class", true, false, true, "title='{$escaper->escapeHtml($label)}'", $escaper->escapeHtml($lang['Unassigned'])) . "
        </div>
    ";

}

/**********************************
* FUNCTION: DISPLAY CONTROL PHASE *
***********************************/
function display_control_phase_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='control_phase'>{$escaper->escapeHtml($lang['ControlPhase'])} : </label>" . 
            create_dropdown("control_phase", NULL, "control_phase", true, false, true, "title='{$escaper->escapeHtml($lang['ControlPhase'])}'", $escaper->escapeHtml($lang['Unassigned'])) . "
        </div>
    ";

}

/***********************************
* FUNCTION: DISPLAY CONTROL NUMBER *
************************************/
function display_control_number_edit2($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='control_number'>{$escaper->escapeHtml($lang['ControlNumber'])} : </label>
            <input type='text' name='control_number' value='' class='form-control' maxlength='100' title='{$escaper->escapeHtml($lang['ControlNumber'])}'>
        </div>
    ";

}

/*********************************************
* FUNCTION: DISPLAY CURRENT CONTROL MATURITY *
**********************************************/
function display_current_maturity_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='control_current_maturity'>{$escaper->escapeHtml($lang['CurrentControlMaturity'])} : </label>" . 
            create_dropdown("control_maturity", get_setting("default_current_maturity"), "control_current_maturity", true, false, true, "title='{$escaper->escapeHtml($lang['CurrentControlMaturity'])}'") . "
        </div>
    ";

}

/*********************************************
 * FUNCTION: DISPLAY DESIGN CE (catalog)     *
 *********************************************/
function display_ce_control_group_edit($display = true): void
{
    global $lang, $escaper;

    if (!function_exists('field_exists_in_table') || !field_exists_in_table('control_group', 'framework_controls')) {
        return;
    }

    $label = $lang['CEControlGroup'] ?? 'Control group';
    $weight_label = $lang['CEControlGroupWeight'] ?? 'Group weight';
    $help = $lang['CEControlGroupHelp']
        ?? 'Group controls by function/domain for weighted CE aggregation. Leave empty for standard combination.';
    $weight_help = $lang['CEControlGroupWeightHelp']
        ?? 'Weight for this group in total CE (0–100%). Equal weights if left empty.';

    echo "
        <div class='form-group ce-control-group-fields'" . ($display ? '' : " style='display: none;'") . ">
            <label for='control_group'>{$escaper->escapeHtml($label)} :</label>
            <input type='text' name='control_group' id='control_group' class='form-control' maxlength='64'
                placeholder='{$escaper->escapeHtml($lang['CEControlGroupPlaceholder'] ?? 'e.g. Access Control')}'
                title='{$escaper->escapeHtml($help)}' />
            <small class='form-text text-muted'>{$escaper->escapeHtml($help)}</small>
        </div>
        <div class='form-group ce-control-group-weight-field'" . ($display ? '' : " style='display: none;'") . ">
            <label for='control_group_weight'>{$escaper->escapeHtml($weight_label)} :</label>
            <input type='number' name='control_group_weight' id='control_group_weight' class='form-control'
                min='0' max='100' step='0.1' placeholder='{$escaper->escapeHtml($lang['CEControlGroupWeightPlaceholder'] ?? 'e.g. 40')}'
                title='{$escaper->escapeHtml($weight_help)}' />
            <small class='form-text text-muted'>{$escaper->escapeHtml($weight_help)}</small>
        </div>
    ";
}

function display_ce_design_percent_edit($display = true, bool $require_de_mode = true): void
{
    global $lang, $escaper;

    if (!function_exists('field_exists_in_table') || !field_exists_in_table('ce_design_percent', 'framework_controls')) {
        return;
    }

    if ($require_de_mode) {
        if (!function_exists('ce_risk_mode_uses_de')) {
            require_once realpath(__DIR__ . '/ce_risk_mode.php');
        }
        if (!ce_risk_mode_uses_de()) {
            return;
        }
    }

    if (!function_exists('ce_design_split_form_enabled')) {
        require_once realpath(__DIR__ . '/ce_design_operating.php');
    }
    $show_split_de = ce_design_split_form_enabled();
    if ($show_split_de) {
        $label_l = $lang['CEDesignDEL'] ?? 'Design Effectiveness (Likelihood) [%]';
        $label_i = $lang['CEDesignDEI'] ?? 'Design Effectiveness (Impact) [%]';
        $help_l = $lang['CEDesignDELHelp']
            ?? 'Effectiveness of control design in reducing likelihood.';
        $help_i = $lang['CEDesignDEIHelp']
            ?? 'Effectiveness of control design in reducing impact.';
        $placeholder = $lang['CEDesignPercentPlaceholder'] ?? 'e.g. 70';
        $legacy_help = $lang['CEDesignPercentDeprecatedHelp']
            ?? 'Legacy single design field (deprecated). DE (L) and DE (I) are used for scoring.';
        if (!function_exists('ce_design_has_split_de_columns') || !ce_design_has_split_de_columns()) {
            $legacy_help = $lang['CEDesignSplitUpgradeHint']
                ?? 'Save uses DE (L) and DE (I) values. Run Admin → Upgrade database to enable separate de_l / de_i columns.';
        }

        echo "
        <div class='form-group ce-design-li-fields'" . ($display ? '' : " style='display: none;'") . ">
            <label for='de_l'>{$escaper->escapeHtml($label_l)} :</label>
            <input type='number' name='de_l' id='de_l' class='form-control'
                min='0' max='100' step='5' placeholder='{$escaper->escapeHtml($placeholder)}'
                title='{$escaper->escapeHtml($help_l)}' />
            <small class='form-text text-muted'>{$escaper->escapeHtml($help_l)}</small>
        </div>
        <div class='form-group ce-design-li-fields'" . ($display ? '' : " style='display: none;'") . ">
            <label for='de_i'>{$escaper->escapeHtml($label_i)} :</label>
            <input type='number' name='de_i' id='de_i' class='form-control'
                min='0' max='100' step='5' placeholder='{$escaper->escapeHtml($placeholder)}'
                title='{$escaper->escapeHtml($help_i)}' />
            <small class='form-text text-muted'>{$escaper->escapeHtml($help_i)}</small>
        </div>
        <input type='hidden' name='ce_design_percent' id='ce_design_percent' value='' />
        <small class='form-text text-muted d-block mb-2 ce-design-legacy-note'>{$escaper->escapeHtml($legacy_help)}</small>
        ";

        return;
    }

    $label = $lang['CEDesignCE'] ?? 'Design CE';
    $help = $lang['CEDesignPercentHelp']
        ?? 'Default design effectiveness for this control definition (0–100%). Used when DE mode is active.';
    $placeholder = $lang['CEDesignPercentPlaceholder'] ?? 'e.g. 70';

    echo "
        <div class='form-group ce-design-percent-field'" . ($display ? '' : " style='display: none;'") . ">
            <label for='ce_design_percent'>{$escaper->escapeHtml($label)} :</label>
            <input type='number' name='ce_design_percent' id='ce_design_percent' class='form-control'
                min='0' max='100' step='0.1' placeholder='{$escaper->escapeHtml($placeholder)}'
                title='{$escaper->escapeHtml($help)}' />
            <small class='form-text text-muted'>{$escaper->escapeHtml($help)}</small>
        </div>
    ";
}

/*********************************************
* FUNCTION: DISPLAY DESIRED CONTROL MATURITY *
**********************************************/
function display_desired_maturity_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='control_desired_maturity'>{$escaper->escapeHtml($lang['DesiredControlMaturity'])} : </label>" . 
            create_dropdown("control_maturity", get_setting("default_current_maturity"), "control_desired_maturity", true, false, true, "title='{$escaper->escapeHtml($lang['DesiredControlMaturity'])}'") . "
        </div>
    ";

}

/*************************************
* FUNCTION: DISPLAY CONTROL PRIORITY *
**************************************/
function display_control_priority_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='control_priority'>{$escaper->escapeHtml($lang['ControlPriority'])} : </label>" . 
            create_dropdown("control_priority", NULL, "control_priority", true, false, true, "title='{$escaper->escapeHtml($lang['ControlPriority'])}'", $escaper->escapeHtml($lang['Unassigned'])) . "
        </div>
    ";

}

/***********************************
* FUNCTION: DISPLAY CONTROL FAMILY *
************************************/
function display_control_family_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='family'>{$escaper->escapeHtml($lang['ControlFamily'])} : </label>" . 
            create_dropdown("family", NULL, "family", true, false, true, "title='{$escaper->escapeHtml($lang['ControlFamily'])}'", $escaper->escapeHtml($lang['Unassigned'])) . "
        </div>
    ";

}

/*********************************
* FUNCTION: DISPLAY CONTROL TYPE *
**********************************/
function display_control_type_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='control_type'>{$escaper->escapeHtml($lang['ControlType'])} : </label>
            <div class='w-100'>" . 
                create_multiple_dropdown("control_type", array(1), returnHtml: true, customHtml: "title='{$escaper->escapeHtml($lang['ControlType'])}'") . "
            </div>
        </div>
    ";

}

/***********************************
* FUNCTION: DISPLAY CONTROL STATUS *
************************************/
function display_control_status_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='control_status'>{$escaper->escapeHtml($lang['ControlStatus'])} : </label>
            <select name='control_status' class='form-select' title='{$escaper->escapeHtml($lang['ControlStatus'])}'>
                <option value='1'>{$escaper->escapeHtml($lang['Pass'])}</option>
                <option value='0'>{$escaper->escapeHtml($lang['Fail'])}</option>
            </select>
        </div>
    ";

}

/***********************************************
* FUNCTION: DISPLAY CONTROL MITIGATION PERCENT *
************************************************/
function display_control_mitigation_percent_edit($display = true) {

    global $lang, $escaper;

    echo "
        <div class='form-group'" . ($display ? "" : " style='display: none;'") . ">
            <label for='mitigation_percent'>{$escaper->escapeHtml($lang['MitigationPercent'])} : </label>
            <input type='number' min='0' max='100' name='mitigation_percent' value='0' class='form-control' title='{$escaper->escapeHtml($lang['MitigationPercent'])}'>
        </div>
    ";

}

/**
 * Control detail view — tab nav (Effectiveness vs Legacy / Advanced).
 */
function display_control_view_tabs_start(int $control_id): string
{
    global $lang, $escaper;

    $suffix = (string) $control_id;
    $tab_effectiveness = $lang['ControlTabEffectiveness'] ?? 'Control/Effectiveness';
    $tab_legacy = $lang['ControlTabLegacy'] ?? 'Legacy / Advanced';

    return "
        <div class='control-view-layers' data-control-id='{$escaper->escapeHtml($suffix)}'>
            <nav class='nav nav-tabs mb-3 control-layer-tabs' role='tablist'>
                <button type='button' class='nav-link active' id='control-view-tab-effectiveness-{$suffix}'
                    data-bs-toggle='tab' data-bs-target='#control-view-pane-effectiveness-{$suffix}'
                    role='tab' aria-controls='control-view-pane-effectiveness-{$suffix}' aria-selected='true'>
                    {$escaper->escapeHtml($tab_effectiveness)}
                </button>
                <button type='button' class='nav-link' id='control-view-tab-legacy-{$suffix}'
                    data-bs-toggle='tab' data-bs-target='#control-view-pane-legacy-{$suffix}'
                    role='tab' aria-controls='control-view-pane-legacy-{$suffix}' aria-selected='false'>
                    {$escaper->escapeHtml($tab_legacy)}
                </button>
            </nav>
            <div class='tab-content control-layer-tab-content'>
    ";
}

function display_control_view_tabs_end(): string
{
    return "
            </div>
        </div>
    ";
}

function display_control_view_tab_pane_start(string $layer, bool $active, int $control_id): string
{
    global $escaper;

    $suffix = (string) $control_id;
    $active_class = $active ? ' show active' : '';
    $pane_id = 'control-view-pane-' . $layer . '-' . $suffix;

    return "
                <div class='tab-pane fade{$active_class}' id='{$pane_id}' role='tabpanel'
                    aria-labelledby='control-view-tab-{$layer}-{$suffix}' tabindex='0'>
    ";
}

function display_control_view_tab_pane_end(): string
{
    return "
                </div>
    ";
}

function display_control_legacy_view_notice_html(): string
{
    global $lang, $escaper;

    $warning = $lang['ControlLegacyNotUsedWarning']
        ?? 'Deprecated — not used in the CE model';
    $label = $lang['ControlLegacyDeprecatedLabel'] ?? 'Legacy fields';

    return "
        <div class='alert alert-secondary py-2 mb-3'>
            <strong>{$escaper->escapeHtml($label)}</strong>
            <div class='small mb-0 mt-1'>{$escaper->escapeHtml($warning)}</div>
        </div>
    ";
}

function display_control_effectiveness_ce_note_html(): string
{
    global $lang, $escaper;

    $note = $lang['ControlCePerRiskNote']
        ?? 'Operational CE (Likelihood / Impact) and current vs planned status are configured when this control is linked to a risk.';

    return "
        <div class='alert alert-info py-2 mb-3'>
            <small class='mb-0'>{$escaper->escapeHtml($note)}</small>
        </div>
    ";
}

function display_control_owner_status_view_row(array $control): string
{
    global $lang, $escaper;

    $status_text = ['1' => $lang['Pass'] ?? 'Pass', '0' => $lang['Fail'] ?? 'Fail'];
    $status_key = (string) ($control['control_status'] ?? '1');
    $status = $status_text[$status_key] ?? $status_text['1'];
    $owner = (string) ($control['control_owner_name'] ?? '');

    return "
        <div class='control-owner-status-row mb-2'>
            <div class='row'>
                <div class='col-md-6'>
                    <div class='row mb-2'>
                        <div class='col-4 text-right'><label>{$escaper->escapeHtml($lang['ControlOwner'])} : </label></div>
                        <div class='col-8'>{$escaper->escapeHtml($owner)}</div>
                    </div>
                </div>
                <div class='col-md-6'>
                    <div class='row mb-2'>
                        <div class='col-4 text-right'><label>{$escaper->escapeHtml($lang['ControlStatus'])} : </label></div>
                        <div class='col-8'>{$escaper->escapeHtml($status)}</div>
                    </div>
                </div>
            </div>
        </div>
    ";
}

function display_control_design_effectiveness_view(array $control): string
{
    global $lang, $escaper;

    if (!display_control_de_hybrid_active()) {
        return '';
    }

    if (!function_exists('ce_resolve_design_effectiveness')) {
        require_once realpath(__DIR__ . '/ce_de_model.php');
    }

    $de = ce_resolve_design_effectiveness($control);
    $pct = (int) round($de * 100);
    $de_label = $lang['DesignEffectiveness'] ?? 'Design Effectiveness (DE)';

    $html = "
        <div class='row mb-2'>
            <div class='col-4 text-right'><label>{$escaper->escapeHtml($de_label)} : </label></div>
            <div class='col-8'><strong>{$pct}%</strong> <span class='text-muted'>({$escaper->escapeHtml(number_format($de, 2))})</span></div>
        </div>
    ";

    if (function_exists('ce_de_scoring_uses_advanced_split') && ce_de_scoring_uses_advanced_split($control)) {
        $label_l = $lang['CEDesignDEL'] ?? 'Design Effectiveness (Likelihood)';
        $label_i = $lang['CEDesignDEI'] ?? 'Design Effectiveness (Impact)';
        $de_l = ce_de_axis_from_row($control, 'de_l');
        $de_i = ce_de_axis_from_row($control, 'de_i');
        if ($de_l !== null) {
            $html .= "
                <div class='row mb-2'>
                    <div class='col-4 text-right'><label>{$escaper->escapeHtml($label_l)} : </label></div>
                    <div class='col-8'>" . (int) round($de_l * 100) . "%</div>
                </div>
            ";
        }
        if ($de_i !== null) {
            $html .= "
                <div class='row mb-2'>
                    <div class='col-4 text-right'><label>{$escaper->escapeHtml($label_i)} : </label></div>
                    <div class='col-8'>" . (int) round($de_i * 100) . "%</div>
                </div>
            ";
        }
    }

    return $html;
}

function display_ce_control_group_view(array $control): string
{
    global $lang, $escaper;

    if (!function_exists('field_exists_in_table') || !field_exists_in_table('control_group', 'framework_controls')) {
        return '';
    }

    $label = $lang['CEControlGroup'] ?? 'Control group';
    $weight_label = $lang['CEControlGroupWeight'] ?? 'Group weight';
    $group = trim((string) ($control['control_group'] ?? ''));
    $weight_raw = $control['control_group_weight'] ?? '';
    $group_display = $group !== '' ? $group : '—';
    $weight_display = ($weight_raw !== '' && $weight_raw !== null) ? $weight_raw : '—';

    return "
        <div class='ce-control-group-view mb-2'>
            <div class='row'>
                <div class='col-md-6'>
                    <div class='row mb-2'>
                        <div class='col-4 text-right'><label>{$escaper->escapeHtml($label)} : </label></div>
                        <div class='col-8'>{$escaper->escapeHtml($group_display)}</div>
                    </div>
                </div>
                <div class='col-md-6'>
                    <div class='row mb-2'>
                        <div class='col-4 text-right'><label>{$escaper->escapeHtml($weight_label)} : </label></div>
                        <div class='col-8'>{$escaper->escapeHtml((string) $weight_display)}</div>
                    </div>
                </div>
            </div>
        </div>
    ";
}

/**
 * Effectiveness tab fields for control detail view.
 */
function display_control_effectiveness_view_layer(array $control): string
{
    $html = display_control_name_view($control['short_name'] ?? '', '');
    $html .= display_control_description_view($control['description'] ?? '', '');
    $html .= display_control_owner_status_view_row($control);
    $html .= display_control_design_effectiveness_view($control);

    return $html;
}

/**
 * Legacy / Advanced tab fields for control detail view.
 *
 * @param array<string, mixed> $control
 * @param array<string, mixed> $batchContext Optional OPT-04 preloaded maps
 */
function display_control_legacy_view_layer(array $control, array $batchContext = []): string
{
    $cid = (int) $control['id'];
    $preloadedFrameworks = array_key_exists('frameworks_by_control', $batchContext)
        ? ($batchContext['frameworks_by_control'][$cid] ?? [])
        : null;
    $preloadedAssets = array_key_exists('assets_by_control', $batchContext)
        ? ($batchContext['assets_by_control'][$cid] ?? [])
        : null;
    $controlTypeMap = array_key_exists('control_type_map', $batchContext)
        ? $batchContext['control_type_map']
        : null;

    $html = display_control_legacy_view_notice_html();
    $html .= display_control_longname_view($control['long_name'] ?? '', '');
    $html .= display_ce_control_group_view($control);
    $html .= display_control_effectiveness_ce_note_html();
    $html .= display_mapping_framework_view($cid, '', $preloadedFrameworks);
    $html .= display_mapping_asset_view($cid, '', $preloadedAssets);
    $html .= display_control_class_view($control['control_class_name'] ?? '', '');
    $html .= display_control_phase_view($control['control_phase_name'] ?? '', '');
    $html .= display_control_number_view2($control['control_number'] ?? '', '');
    $html .= display_control_family_view($control['family_short_name'] ?? '', '');
    $html .= display_control_type_view($control['control_type_ids'] ?? '', '', $controlTypeMap);
    $html .= display_current_maturity_view($control['control_maturity_name'] ?? '', '');
    $html .= display_desired_maturity_view($control['desired_maturity_name'] ?? '', '');
    $html .= display_control_mitigation_percent_view($control['mitigation_percent'] ?? '', '');
    $html .= display_control_priority_view($control['control_priority_name'] ?? '', '');

    return $html;
}

/**
 * Tabbed control detail panel (matches add/edit form layout).
 *
 * @param array<string, mixed> $control
 * @param array<int, array<string, mixed>>|null $active_fields Customization fields (tab_index 2)
 * @param array<string, mixed> $batchContext Optional OPT-04 preloaded maps
 */
function display_control_detail_tabs_view(array $control, ?array $active_fields = null, array $batchContext = []): string
{
    $control_id = (int) ($control['id'] ?? 0);
    $html = display_control_view_tabs_start($control_id);

    $html .= display_control_view_tab_pane_start('effectiveness', true, $control_id);
    if ($active_fields !== null && customization_extra()) {
        $html .= display_detail_control_fields_view(null, $active_fields, $control, 'effectiveness', [
            'ControlOwner',
            'ControlStatus',
            'ControlDesignCE',
            'CEDesignPercent',
        ]);
        $html .= display_control_owner_status_view_row($control);
        $html .= display_control_design_effectiveness_view($control);
    } else {
        $html .= display_control_effectiveness_view_layer($control);
    }
    $html .= display_control_view_tab_pane_end();

    $html .= display_control_view_tab_pane_start('legacy', false, $control_id);
    if ($active_fields !== null && customization_extra()) {
        $html .= display_control_legacy_view_notice_html();
        $html .= display_ce_control_group_view($control);
        $html .= display_control_effectiveness_ce_note_html();
        $html .= display_detail_control_fields_view(null, $active_fields, $control, 'legacy', ['ControlGroup', 'CEControlGroup']);
    } else {
        $html .= display_control_legacy_view_layer($control, $batchContext);
    }
    $html .= display_control_view_tab_pane_end();

    $html .= display_control_view_tabs_end();

    if (function_exists('display_control_coverage_panel')) {
        $preloadedCoverage = array_key_exists('coverage_by_control', $batchContext)
            ? ($batchContext['coverage_by_control'][$control_id] ?? null)
            : null;
        $html .= display_control_coverage_panel($control_id, $preloadedCoverage);
    }

    // R7-W9: Read-only Control Family & Measure Traceability panel (preserves all existing Details & Measures)
    if (!empty($batchContext['traceability_enabled']) && $control_id > 0) {
        $mapInfo = $batchContext['legacy_mapping_counts_by_control'][$control_id] ?? ['total' => 0, 'approved' => 0, 'non_approved' => 0, 'direct_families' => []];
        $approvedCnt = (int) ($mapInfo['approved'] ?? 0);
        $nonApprovedCnt = (int) ($mapInfo['non_approved'] ?? 0);
        $directFams = is_array($mapInfo['direct_families'] ?? null) ? $mapInfo['direct_families'] : [];
        $badgeHtml = '';
        foreach ($directFams as $df) {
            $fCode = htmlspecialchars((string) ($df['family_code'] ?? ''), ENT_QUOTES, 'UTF-8');
            $fName = htmlspecialchars((string) ($df['family_name'] ?? ''), ENT_QUOTES, 'UTF-8');
            $badgeHtml .= "<span class='badge bg-primary ms-1' title='Control Family: {$fName}'>{$fCode}</span>";
        }
        if ($approvedCnt > 0) {
            $badgeHtml .= "<span class='badge bg-success ms-2'>{$approvedCnt} Approved Mapping" . ($approvedCnt === 1 ? '' : 's') . "</span>";
        }
        if ($nonApprovedCnt > 0) {
            $badgeHtml .= "<span class='badge bg-warning text-dark ms-1'>{$nonApprovedCnt} Non-Approved</span>";
        }
        if ($approvedCnt === 0 && $nonApprovedCnt === 0 && $directFams === []) {
            $badgeHtml .= "<span class='badge bg-secondary ms-2'>No Family / Enterprise Mapping</span>";
        }
        $html .= "
        <div class='mt-3 border rounded bg-white r7-legacy-traceability-card' data-control-id='{$control_id}'>
            <div class='d-flex flex-wrap justify-content-between align-items-center px-3 py-2 bg-light border-bottom'>
                <div class='fw-semibold small text-uppercase'>
                    <i class='fa fa-sitemap me-1 text-primary'></i>Control Family &amp; Measure Traceability
                    {$badgeHtml}
                </div>
                <div class='d-flex gap-2'>
                    <button type='button' class='btn btn-xs btn-outline-primary r7-trace-toggle-btn' data-control-id='{$control_id}' aria-expanded='false'>
                        <i class='fa fa-chevron-down me-1'></i>Show Traceability
                    </button>
                </div>
            </div>
            <div class='p-3 d-none r7-trace-body' data-control-id='{$control_id}' data-loaded='0'>
                <div class='text-muted small'>Click \"Show Traceability\" to load Enterprise Mappings, Control Families, Implementations, and Control Measures.</div>
            </div>
        </div>";
    }

    return $html;
}

/***************************************************
* FUNCTION: DISPLAY DETAIL CONTROL FIELDS FOR VIEW *
****************************************************/
function display_detail_control_fields_view($panel_name, $fields, $control, ?string $layer = null, array $skip = []) {

    global $lang, $escaper;

    $html = "";

    foreach ($fields as $field) {

        if ($layer !== null) {
            if ((int) ($field['is_basic'] ?? 0) === 1) {
                if (control_field_layer((string) $field['name']) !== $layer) {
                    continue;
                }
                if ($skip !== [] && in_array((string) $field['name'], $skip, true)) {
                    continue;
                }
            } elseif ($layer !== 'legacy') {
                continue;
            }
        } elseif ($field['panel_name'] != $panel_name || $field['tab_index'] != 2) {
            continue;
        }

        if ($field['is_basic'] == 1) {

            if ($field['active'] == 0) {
                continue;
            }

            $field['name'] = str_replace("_view", "", $field['name'], $field['name']);

            switch ($field['name']) {
                case 'ControlShortName':
                    $html .= display_control_name_view($control['short_name'], $panel_name ?? '');
                    break;
                case 'ControlLongName':
                    $html .= display_control_longname_view($control['long_name'], $panel_name ?? '');
                    break;
                case 'ControlDescription':
                    $html .= display_control_description_view($control['description'], $panel_name ?? '');
                    break;
                case 'SupplementalGuidance':
                    $html .= display_supplemental_guidance_view($control['supplemental_guidance'], $panel_name ?? '');
                    break;
                case 'ControlOwner':
                    $html .= display_control_owner_view($control['control_owner_name'], $panel_name ?? '');
                    break;
                case 'MappedControlFrameworks':
                    $html .= display_mapping_framework_view($control['id'], $panel_name ?? '');
                    break;
                case 'MappedAssets':
                    $html .= display_mapping_asset_view($control['id'], $panel_name ?? '');
                    break;
                case 'ControlClass':
                    $html .= display_control_class_view($control['control_class_name'], $panel_name ?? '');
                    break;
                case 'ControlPhase':
                    $html .= display_control_phase_view($control['control_phase_name'], $panel_name ?? '');
                    break;
                case 'ControlNumber':
                    $html .= display_control_number_view2($control['control_number'], $panel_name ?? '');
                    break;
                case 'CurrentControlMaturity':
                    $html .= display_current_maturity_view($control['control_maturity_name'], $panel_name ?? '');
                    break;
                case 'DesiredControlMaturity':
                    $html .= display_desired_maturity_view($control['desired_maturity_name'], $panel_name ?? '');
                    break;
                case 'ControlPriority':
                    $html .= display_control_priority_view($control['control_priority_name'], $panel_name ?? '');
                    break;
                case 'ControlFamily':
                    $html .= display_control_family_view($control['family_short_name'], $panel_name ?? '');
                    break;
                case 'ControlType':
                    $html .= display_control_type_view($control['control_type_ids'], $panel_name ?? '');
                    break;
                case 'ControlStatus':
                    $html .= display_control_status_view($control['control_status'], $panel_name ?? '');
                    break;
                case 'MitigationPercent':
                    $html .= display_control_mitigation_percent_view($control['mitigation_percent'], $panel_name ?? '');
                    break;
                case 'ControlDesignCE':
                case 'CEDesignPercent':
                    $html .= display_control_design_effectiveness_view($control);
                    break;
                case 'ControlGroup':
                case 'CEControlGroup':
                    $html .= display_ce_control_group_view($control);
                    break;
            }

        } else {

            if ($field['active'] == 0) {
                continue;
            }
            
            // If customization extra is enabled
            if (customization_extra()) {

                // Include the extra
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                $custom_value = get_plan_custom_field_name_by_row_id($field, $control["id"], "control");

                $panel = $panel_name ?? '';
                if ($panel === 'top' || $panel === 'bottom') {
                    $span1 = "col-2";
                    $span2 = "col-10";
                } else {
                    $span1 = "col-4";
                    $span2 = "col-8";
                }

                $html .= "
                    <div class='row mb-2 {$panel}'>
                        <div class='{$span1} text-right'><label>{$escaper->escapeHtml($field['name'])} : </label></div>
                        <div class='{$span2}'>{$escaper->escapeHtml($custom_value)}</div>
                    </div>
                ";

            }
        }
    }

    return $html;

}

/**************************************
* FUNCTION: DISPLAY CONTROL NAME VIEW *
***************************************/
function display_control_name_view($short_name, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['ControlShortName'])} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($short_name)}</div>
        </div>
    ";

    return $html;

}

/**************************************
* FUNCTION: DISPLAY CONTROL LONG NAME *
***************************************/
function display_control_longname_view($long_name, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['ControlLongName'])} : </label></div>
            <div class='{$span2} control-longname'>{$escaper->escapeHtml($long_name)}</div>
        </div>
    ";

    return $html;

}

/****************************************
* FUNCTION: DISPLAY CONTROL DESCRIPTION *
*****************************************/
function display_control_description_view($description, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['Description'])} : </label></div>
            <div class='{$span2} control-description'>{$escaper->purifyHtml($description)}</div>
        </div>
    ";

    return $html;

}

/******************************************
* FUNCTION: DISPLAY SUPPLEMENTAL GUIDANCE *
*******************************************/
function display_supplemental_guidance_view($supplemental_guidance, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['SupplementalGuidance'])} : </label></div>
            <div class='{$span2} control-supplemental-guidance'>{$escaper->purifyHtml($supplemental_guidance)}</div>
        </div>
    ";
    
    return $html;

}

/**********************************
* FUNCTION: DISPLAY CONTROL OWNER *
***********************************/
function display_control_owner_view($control_owner_name, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['ControlOwner'])} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($control_owner_name)}</div>
        </div>
    ";

    return $html;

}

/**********************************************
* FUNCTION: DISPLAY CONTROL MAPPING FRAMEWORK *
***********************************************/
function display_mapping_framework_view($control_id, $panel_name="", ?array $preloaded_frameworks = null) {

    global $lang, $escaper;

    $mapped_frameworks = $preloaded_frameworks !== null
        ? $preloaded_frameworks
        : get_mapping_control_frameworks($control_id);

    $html = "
        <div class='mb-2'>
            <label>{$escaper->escapeHtml($lang['MappedControlFrameworks'])} : </label>
            <div class='bg-light border p-3'>
                <table width='100%' class='table table-bordered mb-0'>
                    <tr>
                        <th width='65%'>{$escaper->escapeHtml($lang['Framework'])}</th>
                        <th width='35%'>{$escaper->escapeHtml($lang['Control'])}</th>
                    </tr>
    ";

    foreach ($mapped_frameworks as $framework) {
        $html .= "
                    <tr>
                        <td>{$escaper->escapeHtml($framework['framework_name'])}</td>
                        <td>{$escaper->escapeHtml($framework['reference_name'])}</td>
                    </tr>
        ";
    }

    $html .= "
                </table>
            </div>
        </div>
    ";

    return $html;

}

/******************************************
* FUNCTION: DISPLAY CONTROL MAPPING ASSET *
*******************************************/
function display_mapping_asset_view($control_id, $panel_name="", ?array $preloaded_assets = null) {

    global $lang, $escaper;

    $mapped_assets = $preloaded_assets !== null
        ? $preloaded_assets
        : get_control_to_assets($control_id);

    $html = "
        <div class='mb-2'>
            <label>{$escaper->escapeHtml($lang['MappedAssets'])} : </label>
            <div class='bg-light border p-3'>
                <table width='100%' class='table table-bordered mb-0'>
                    <tr>
                        <th width='45%'>{$escaper->escapeHtml($lang['CurrentMaturity'])}</th>
                        <th width='55%'>{$escaper->escapeHtml($lang['Asset'])}</th>
                    </tr>
    ";

    foreach ($mapped_assets as $assets) {

        $asset_names = [];

        if ($assets['asset_name']) $asset_names[] = $escaper->escapeHtml($assets['asset_name']);
        if ($assets['asset_group_name']) $asset_names[] = "<b>" . $escaper->escapeHtml($assets['asset_group_name']) . "</b>";
        $html .= "
                    <tr>
                        <td>{$escaper->escapeHtml($assets['control_maturity_name'])}</td>
                        <td>" . (implode(",", $asset_names )) . "</td>
                    </tr>
        ";

    }

    $html .= "
                </table>
            </div>
        </div>
    ";

    return $html;

}

/**********************************
* FUNCTION: DISPLAY CONTROL CLASS *
***********************************/
function display_control_class_view($control_class_name, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $label = $lang['Domain'] ?? 'Domain';

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($label)} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($control_class_name)}</div>
        </div>
    ";

    return $html;

}

/**********************************
* FUNCTION: DISPLAY CONTROL PHASE *
***********************************/
function display_control_phase_view($control_phase_name, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['ControlPhase'])} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($control_phase_name)}</div>
        </div>
    ";
    
    return $html;

}

/***********************************
* FUNCTION: DISPLAY CONTROL NUMBER *
************************************/
function display_control_number_view2($control_number, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['ControlNumber'])} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($control_number)}</div>
        </div>
    ";

    return $html;

}

/*********************************************
* FUNCTION: DISPLAY CURRENT CONTROL MATURITY *
**********************************************/
function display_current_maturity_view($control_maturity_name, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['CurrentControlMaturity'])} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($control_maturity_name)}</div>
        </div>
    ";

    return $html;

}

/*********************************************
* FUNCTION: DISPLAY DESIRED CONTROL MATURITY *
**********************************************/
function display_desired_maturity_view($desired_maturity_name, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['DesiredControlMaturity'])} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($desired_maturity_name)}</div>
        </div>
    ";

    return $html;

}

/*************************************
* FUNCTION: DISPLAY CONTROL PRIORITY *
**************************************/
function display_control_priority_view($control_priority_name, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['ControlPriority'])} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($control_priority_name)}</div>
        </div>
    ";

    return $html;

}

/***********************************
* FUNCTION: DISPLAY CONTROL FAMILY *
************************************/
function display_control_family_view($family_short_name, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['ControlFamily'])} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($family_short_name)}</div>
        </div>
    ";

    return $html;

}

/*********************************
* FUNCTION: DISPLAY CONTROL TYPE *
**********************************/
function display_control_type_view($control_type_ids, $panel_name="", ?array $control_type_map = null) {

    global $lang, $escaper;

    if ($control_type_map !== null) {
        $rawIds = is_array($control_type_ids)
            ? $control_type_ids
            : array_filter(explode(',', (string) $control_type_ids), static fn($v) => $v !== '');
        $names = [];
        foreach ($rawIds as $tid) {
            $iv = (int) trim((string) $tid);
            if (isset($control_type_map[$iv]) && $control_type_map[$iv] !== '') {
                $names[] = $control_type_map[$iv];
            }
        }
        $control_types = implode(', ', $names);
    } else {
        $control_types = get_names_by_multi_values("control_type", $control_type_ids);
    }

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['ControlType'])} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($control_types)}</div>
        </div>
    ";

    return $html;

}

/***********************************
* FUNCTION: DISPLAY CONTROL STATUS *
************************************/
function display_control_status_view($control_status, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $status_text = array("1" => $escaper->escapeHtml($lang["Pass"]), "0" => $escaper->escapeHtml($lang["Fail"]));
    
    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['ControlStatus'])} : </label></div>
            <div class='{$span2}'>{$status_text[$control_status]}</div>
        </div>
    ";
    
    return $html;

}

/***********************************************
* FUNCTION: DISPLAY CONTROL MITIGATION PERCENT *
************************************************/
function display_control_mitigation_percent_view($mitigation_percent, $panel_name="") {

    global $lang, $escaper;

    if ($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $html = "
        <div class='row mb-2 {$panel_name}'>
            <div class='{$span1} text-right'><label>{$escaper->escapeHtml($lang['MitigationPercent'])} : </label></div>
            <div class='{$span2}'>{$escaper->escapeHtml($mitigation_percent)}</div>
        </div>
    ";

    return $html;
    
}

/******************************
 * FUNCTION: FRAMEWORK EXISTS *
 ******************************/
function framework_exists($framework_name)
{
    // Open the database connection
    $db = db_open();

    // Get the list of existing frameworks in SimpleRisk
    $stmt = $db->prepare("SELECT `value`,`name` FROM `frameworks`;");
    $stmt->execute();
    $frameworks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Close the database connection
    db_close($db);

    // For each framework
    foreach($frameworks as $framework)
    {
        // If the framework name matches the one we were provided
        if (try_decrypt($framework['name']) === $framework_name)
        {
            // We found the framework so return the framework id
            return $framework['value'];
        }
    }

    // We never found the framework so return false
    return false;
}

/******************************************
 * FUNCTION: GET FRAMEWORKS BY CONTROL ID *
 ******************************************/
function get_frameworks_by_control_id($control_id)
{
    // Open the database connection
    $db = db_open();

    // Query the database
    $stmt = $db->prepare("SELECT framework FROM `framework_control_mappings` WHERE `control_id` = :control_id");
    $stmt->bindParam(":control_id", $control_id, PDO::PARAM_INT);

    $stmt->execute();

    $frameworks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Close the database connection
    db_close($db);

    // Return the array of frameworks for the control
    return $frameworks;
}

?>