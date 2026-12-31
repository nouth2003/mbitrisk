# Phase 7: Cleanup - Remove Old Logic

## Overview
Remove manager-based access logic, prefix mapping logic, and manual risk code input to complete the unification.

---

## 1. Remove Manager-Based Access Logic

### Files to Update

#### includes/functions.php
**Manager references found in:**
- Line 664-669: Manager column definition in customization fields
- Line 2004: Manager in column list
- Line 2694, 2663, 2962: `open_owners_manager` dashboard charts
- Line 6462-6539: `add_user()` function - manager parameter
- Line 6587-6635: `update_user()` function - manager parameter
- Line 6925-7075: `submit_risk()` function - manager parameter
- Line 7071, 7171: Manager binding in SQL
- Line 9081-9084, 9144: Manager parameter handling in risk submission
- Line 9191: Manager in audit trail
- Line 9996-10000: Manager in sort query
- Line 10192, 10270, 10290, 10336, 10414, 10490, 10570: Manager in SELECT queries (LEFT JOIN user h ON b.manager = h.value)

**Changes needed:**
1. Remove `manager` column from user table (database migration)
2. Remove manager parameter from `add_user()` function
3. Remove manager parameter from `update_user()` function
4. Remove manager parameter from `submit_risk()` function
5. Remove manager from SQL queries (SELECT, JOIN, WHERE, ORDER BY)
6. Remove manager from dashboard configurations
7. Remove manager from audit trail logic
8. Replace manager-based access with RBAC scope filtering

#### Other files with manager references:
- includes/display.php
- includes/authenticate.php
- includes/cloned_functions.php
- includes/api.php
- includes/upgrade.php
- includes/review_cycles.php
- includes/rbac_scope.php
- includes/assessments.php
- includes/displayrisks.php
- includes/install.php
- includes/reporting.php
- includes/cloned_functions_backup.php
- includes/rbac.php

**Action:** Review each file and remove manager-based logic, replace with RBAC scope filtering.

---

## 2. Remove Prefix Mapping Logic

### Files to Update

#### includes/functions.php
**Prefix-related functions to remove:**
- `get_risk_prefix_by_code()` - Get prefix by code
- `validate_risk_prefix()` - Validate prefix is active
- `get_all_risk_prefixes()` - Get all prefixes
- Any other prefix_* functions

**SQL queries to update:**
- Remove references to `risk_prefixes` table
- Remove `prefix_id` column from queries (already done in Phase 1)
- Remove prefix validation logic

#### governance/import_risks.php
**Lines to remove:**
- Lines 360-389: Prefix validation and lookup logic
- Lines 392-426: Legacy risk_code and prefix handling
- Remove prefix_id parameter from submit_risk() calls

**Changes needed:**
1. Remove prefix_id from import template
2. Remove prefix validation
3. Remove prefix lookup logic
4. Remove manual risk_code input from import

#### management/index.php
**Changes needed:**
1. Remove prefix_id dropdown from risk submission form
2. Remove manual risk_code input field
3. Auto-generate risk_code based on center.prefix + '-' + risk.id

---

## 3. Remove Manual Risk Code Input

### Files to Update

#### governance/import_risks.php
**Changes:**
- Remove risk_code column from import template
- Remove legacy_risk_code handling
- Risk code should be auto-generated only

#### management/index.php
**Changes:**
- Remove risk_code input field from form
- Make risk_code read-only or hidden
- Auto-generate risk_code on risk creation

#### All risk editing forms
**Changes:**
- Remove manual risk_code editing capability
- Risk code should be auto-generated and not editable

---

## Database Migration for Phase 7

### Remove manager column from user table
```sql
ALTER TABLE user DROP COLUMN manager;
```

### Remove manager column references from risks table
```sql
ALTER TABLE risks DROP COLUMN manager;
```

### Note: The risks table may not have a manager column directly, but it has manager_id which references the user table. This needs to be removed and replaced with team-based access.

---

## Application Logic Changes

### Replace Manager-Based Access with RBAC Scope

**Old logic:**
```php
// Check if user is manager of a risk
if ($user_id == $risk['manager']) {
    // Allow access
}
```

**New logic:**
```php
// Use RBAC scope filtering
$scope = build_scope_condition($user_id);
$condition = $scope['condition'];
$params = $scope['params'];

// Apply scope condition to queries
$query = "SELECT * FROM risks WHERE $condition";
$stmt = $db->prepare($query);
$stmt->execute($params);
```

---

## Execution Plan

### Step 1: Database Migration
1. Remove manager column from user table
2. Remove manager column from risks table (if exists)

### Step 2: Update functions.php
1. Remove manager parameter from add_user()
2. Remove manager parameter from update_user()
3. Remove manager parameter from submit_risk()
4. Remove manager from SQL queries
5. Remove manager from dashboard configurations
6. Remove manager from audit trail logic

### Step 3: Update import_risks.php
1. Remove prefix validation logic
2. Remove prefix_id handling
3. Remove manual risk_code input
4. Implement auto-derive center_id from team
5. Implement auto-generate risk_code

### Step 4: Update risk submission forms
1. Remove manager dropdown
2. Remove prefix dropdown
3. Remove manual risk_code input
4. Make team_id required
5. Auto-generate risk_code

### Step 5: Update all other files with manager references
1. Review each file listed above
2. Remove manager-based logic
3. Replace with RBAC scope filtering

### Step 6: Testing
1. Test user creation without manager
2. Test risk submission without manager and prefix
3. Test risk import with new logic
4. Test RBAC scope filtering
5. Test dashboard without manager charts

---

## Rollback Plan

If issues arise:
1. Revert application code changes via git
2. Restore database from backup
3. Keep backup of manager column data if needed for migration

---

## Notes

- **Test thoroughly**: Manager-based logic is deeply embedded in the codebase
- **Data migration**: Need to ensure existing risks have proper team_id and center_id before removing manager
- **User communication**: Inform users that manager role is being replaced with RBAC scope
- **Backup first**: Always backup database and code before cleanup
