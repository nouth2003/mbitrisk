# RBAC Audit Report

**Date**: 2026-04-10  
**Objective**: Audit current permission system to design new RBAC model

---

## PHASE 1: CURRENT PERMISSION SYSTEM AUDIT

### 1.1 Permission Functions Found

#### Core Permission Functions (in `/includes/permissions.php`)

| Function | Location | Purpose |
|----------|----------|---------|
| `check_permission($permission)` | permissions.php:51 | Checks if user has specific permission via $_SESSION |
| `has_permission($permission)` | permissions.php:162 | Returns true if permission exists in $_SESSION |
| `enforce_permission($permission)` | permissions.php:81 | Redirects to login if permission not granted |
| `get_permissions_of_user($user_id)` | permissions.php:380 | Gets all permissions for a user |
| `update_permissions($user_id, $permissions)` | permissions.php:341 | Updates user permissions |
| `user_has_permission($user_id, $permission_key)` | permissions.php:456 | Database-level permission check |

#### Review Cycle Specific Permissions

| Permission | Usage Location | Purpose |
|------------|-----------------|---------|
| `review_cycle_create` | review_cycles.php:38 | Create new review cycles |
| `review_cycle_approve` | review_cycles.php:276, review_cycle_detail.php:37 | Approve review cycles and view managed users' cycles |

#### Legacy Permission System (Backwards Compatibility)

The system has a legacy permission system using boolean columns in the `user` table:
- `admin` (boolean)
- Individual permission columns (e.g., `governance`, `riskmanagement`, `compliance`, etc.)

Current possible permissions (from permissions.php:173-216):
```
governance, riskmanagement, compliance, assessments, asset, admin,
review_veryhigh, accept_mitigation, review_high, review_medium,
review_low, review_insignificant, submit_risks, modify_risks,
plan_mitigations, close_risks, add_new_frameworks, modify_frameworks,
delete_frameworks, add_new_controls, modify_controls, delete_controls,
add_documentation, modify_documentation, delete_documentation,
comment_risk_management, comment_compliance, view_exception,
create_exception, update_exception, delete_exception, approve_exception,
add_projects, delete_projects, manage_projects, define_tests,
edit_tests, delete_tests, initiate_audits, modify_audits,
reopen_audits, delete_audits
```

### 1.2 Hardcoded Role Checks

#### Admin Checks

| Location | Pattern | Context |
|----------|---------|---------|
| review_cycle_detail.php:28 | `$_SESSION['admin']` | Admin bypass for view permissions |
| review_cycles.php:38 | `$_SESSION['admin']` | Admin can create cycles |
| review_cycles.php:132 | `$_SESSION['admin']` | Admin check for cycle creation |
| review_cycles.php:376 | `$_SESSION['admin']` | Admin check for approve/reject |
| governance/import_risks.php:111 | `$_SESSION['admin']` | Legacy migration restriction |
| reports/dynamic_risk_report.php:81 | `$_SESSION['admin']` | Private selection access |

#### Manager Checks

| Location | Pattern | Context |
|----------|---------|---------|
| review_cycle_detail.php:39 | `owner['manager'] === $current_user_id` | Manager can view managed users' cycles |
| review_cycles.php:278 | `manager = :manager_user_id` | Manager sees cycles from managed users |
| review_cycles.php:249 | `u.manager = :manager_id` | Manager sees submitted cycles |

### 1.3 Database Query Filters

#### User ID Filters

| Location | Query Pattern | Context |
|----------|---------------|---------|
| review_cycles.php:273 | `created_by_user_id = :current_user_id` | User sees own cycles |
| review_cycles.php:278 | `created_by_user_id IN (SELECT value FROM user WHERE manager = :manager_user_id)` | Manager sees managed users' cycles |
| review_cycles.php:283 | `id IN (SELECT review_cycle_id FROM review_cycle_risk_approvals WHERE reviewer_id = :reviewer_user_id)` | Reviewer sees assigned cycles |

#### Team ID Filters

| Location | Query Pattern | Context |
|----------|---------------|---------|
| governance/manage_leaders.php:72 | `t.team_leader_user_id` | Team leader assignment |
| governance/vps_optimize.php:52 | `t.team_leader_user_id` | Team leader query |

#### Center ID Filters

| Location | Query Pattern | Context |
|----------|---------------|---------|
| governance/manage_leaders.php:99 | `c.center_director_user_id` | Center director assignment |
| governance/center_director_check.php:14 | `c.center_director_user_id` | Center director check |

#### Reviewer ID Filters (Review Cycle Approval System)

| Location | Query Pattern | Context |
|----------|---------------|---------|
| review_cycles.php:1444 | `reviewer_id = :reviewer_id` | Create Level 1 approval |
| review_cycles.php:1527 | `reviewer_id = :reviewer_id` | Create Level 2 approval |
| review_cycles.php:1570 | `reviewer_id !== $current_user_id` | Only assigned reviewer can act |
| review_cycles_display.php:1102 | `reviewer_id === $current_user_id` | Show only user's approvals |
| review_cycles_display.php:1192 | `reviewer_id === $current_user_id` | Only assigned reviewer can act |
| review_cycles_display.php:1247 | `reviewer_id === $current_user_id` | Only assigned reviewer can act |

### 1.4 Database Tables Related to Permissions

#### User Table Structure

Based on audit findings, the `user` table contains:
- `value` (INT) - Primary key
- `username` (VARCHAR)
- `name` (VARCHAR)
- `admin` (BOOLEAN) - Admin flag
- `manager` (INT) - Manager user ID reference
- Individual permission columns (legacy system)
- `enabled` (BOOLEAN) - User enabled status

#### Review Cycle Related Tables

| Table | Purpose | Key Columns |
|-------|---------|-------------|
| `risk_review_cycles` | Review cycle records | `created_by_user_id`, `center_id` |
| `review_cycle_risk_approvals` | Approval workflow | `reviewer_id`, `approval_level`, `review_cycle_id` |
| `review_cycle_centers` | Center definitions | `center_director_user_id` |
| `teams` | Team definitions | `team_leader_user_id` |

#### Permission System Tables

| Table | Purpose | Key Columns |
|-------|---------|-------------|
| `permissions` | Permission definitions | `id`, `key`, `name`, `description` |
| `permission_to_user` | User-permission mapping | `user_id`, `permission_id` |
| `permission_groups` | Permission groups | `id`, `name`, `description` |
| `permission_to_permission_group` | Permission-group mapping | `permission_id`, `permission_group_id` |
| `role` | Role definitions | `value`, `name`, `admin`, `default` |
| `role_responsibilities` | Role-permission mapping | `role_id`, `permission_id` |

### 1.5 APIs Affected by RBAC

| API Endpoint | Current Permission Check | Impact |
|-------------|-------------------------|--------|
| `/api/review_cycles` | `has_permission('review_cycle_create')` | Create cycles |
| Review cycle approval | `has_permission('review_cycle_approve')` | Approve/reject cycles |
| Risk viewing | Various permission checks | View risks |
| Risk editing | Various permission checks | Edit risks |

### 1.6 Conflict Risk Points

#### High Risk Areas

1. **Dual Permission Systems**
   - Legacy: Boolean columns in `user` table
   - Modern: `permissions` + `permission_to_user` tables
   - Risk: Inconsistency between systems

2. **Admin Override Pattern**
   - Multiple `$_SESSION['admin']` checks bypass permission logic
   - Risk: Admin can bypass all permission checks

3. **Manager-Based Visibility**
   - Manager field in user table creates hierarchical access
   - Risk: Not aligned with proposed RBAC roles

4. **Reviewer Assignment Hardcoding**
   - `reviewer_id` in approval system directly references user IDs
   - Risk: Not aligned with role-based assignment

5. **Team/Center Leader Direct Assignment**
   - `team_leader_user_id` and `center_director_user_id` are direct user references
   - Risk: Not aligned with role-based leadership

#### Medium Risk Areas

1. **Permission Check Inconsistency**
   - Some places use `has_permission()`, others use `check_permission()`
   - Risk: Different behavior between functions

2. **Session-Based vs Database-Based**
   - Some checks use `$_SESSION`, others query database
   - Risk: Stale session data

### 1.7 Current Permission Flow

#### Review Cycle Creation Flow

```
User Request
  ↓
Check: $_SESSION['admin'] OR has_permission('review_cycle_create')
  ↓
If admin OR has permission → Allow
  ↓
Else → Deny
```

#### Review Cycle Approval Flow

```
User Request
  ↓
Check: $_SESSION['admin'] OR has_permission('review_cycle_approve')
  ↓
If admin OR has permission → Check manager relationship
  ↓
If manager of cycle owner → Allow
  ↓
Else → Check reviewer assignment
  ↓
If reviewer_id matches current_user → Allow
  ↓
Else → Deny
```

#### Risk Viewing Flow

```
User Request
  ↓
Check: $_SESSION['admin']
  ↓
If admin → Allow all
  ↓
Else → Check ownership (created_by_user_id)
  ↓
If owner → Allow
  ↓
Else → Check manager relationship
  ↓
If manager → Allow
  ↓
Else → Check reviewer assignment
  ↓
If reviewer → Allow
  ↓
Else → Deny
```

---

## PHASE 2: PROPOSED RBAC MODEL

### 2.1 Target Roles

| Role | Description | Scope | Permissions |
|------|-------------|-------|-------------|
| **ADMIN** | System administrator | GLOBAL | Full access to all resources |
| **RISK_MANAGER** | Risk management oversight | GLOBAL | View all risks, edit risks, manage risk lifecycle |
| **CENTER_DIRECTOR** | Center-level oversight | CENTER | View/edit risks in assigned center, approve Level 2 |
| **DEPARTMENT_HEAD** | Team-level oversight (Team Leader) | TEAM | View/edit risks in assigned team, approve Level 1 |
| **RISK_COORDINATOR** | Risk submission and editing | TEAM | View/edit risks in assigned team, no approval |

### 2.2 Proposed Database Schema

#### New Tables (Non-Destructive)

```sql
-- 1. roles table
CREATE TABLE rbac_roles (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) UNIQUE NOT NULL,
    description TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 2. user_roles table
CREATE TABLE rbac_user_roles (
    user_id INT NOT NULL,
    role_id INT NOT NULL,
    assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    assigned_by INT,
    PRIMARY KEY (user_id, role_id),
    FOREIGN KEY (user_id) REFERENCES user(value),
    FOREIGN KEY (role_id) REFERENCES rbac_roles(id)
);

-- 3. user_scope table
CREATE TABLE rbac_user_scope (
    user_id INT PRIMARY KEY,
    scope_type ENUM('GLOBAL', 'CENTER', 'TEAM') NOT NULL,
    center_id INT NULL,
    team_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES user(value),
    FOREIGN KEY (center_id) REFERENCES review_cycle_centers(value),
    FOREIGN KEY (team_id) REFERENCES teams(value)
);
```

### 2.3 Role Mapping Heuristics

Based on current data analysis:

```php
// Rule 1: Admin users
IF user.admin = 1
  → Assign: ADMIN
  → Scope: GLOBAL

// Rule 2: Risk managers (users with many risk permissions)
IF user has multiple risk-related permissions
  → Assign: RISK_MANAGER
  → Scope: GLOBAL

// Rule 3: Center directors (assigned to center, not team)
IF user is center_director_user_id in any center
  AND user is NOT team_leader_user_id in any team
  → Assign: CENTER_DIRECTOR
  → Scope: CENTER (with specific center_id)

// Rule 4: Department heads (team leaders with approval)
IF user is team_leader_user_id in any team
  AND user has review_cycle_approve permission
  → Assign: DEPARTMENT_HEAD
  → Scope: TEAM (with specific team_id)

// Rule 5: Risk coordinators (team leaders without approval)
IF user is team_leader_user_id in any team
  AND user does NOT have review_cycle_approve permission
  → Assign: RISK_COORDINATOR
  → Scope: TEAM (with specific team_id)
```

### 2.4 Permission Function Logic

```php
// View permissions
function can_view_risk($user_id, $risk) {
    $role = get_user_role($user_id);
    $scope = get_user_scope($user_id);
    
    switch($role) {
        case 'ADMIN':
        case 'RISK_MANAGER':
            return true; // Full view access
        case 'CENTER_DIRECTOR':
            return $risk['center_id'] == $scope['center_id'];
        case 'DEPARTMENT_HEAD':
        case 'RISK_COORDINATOR':
            return $risk['team_id'] == $scope['team_id'];
        default:
            return false;
    }
}

// Edit permissions
function can_edit_risk($user_id, $risk) {
    $role = get_user_role($user_id);
    $scope = get_user_scope($user_id);
    
    switch($role) {
        case 'ADMIN':
        case 'RISK_MANAGER':
            return true; // Full edit access
        case 'CENTER_DIRECTOR':
            return $risk['center_id'] == $scope['center_id'];
        case 'DEPARTMENT_HEAD':
        case 'RISK_COORDINATOR':
            return $risk['team_id'] == $scope['team_id'];
        default:
            return false;
    }
}

// Approval permissions
function can_approve($user_id, $cycle, $level) {
    $role = get_user_role($user_id);
    $scope = get_user_scope($user_id);
    
    switch($role) {
        case 'ADMIN':
            return true; // Full approval access
        case 'RISK_MANAGER':
            return false; // No approval rights
        case 'CENTER_DIRECTOR':
            return $level == 2 && $cycle['center_id'] == $scope['center_id'];
        case 'DEPARTMENT_HEAD':
            return $level == 1 && has_team_risks_in_cycle($user_id, $cycle['id']);
        case 'RISK_COORDINATOR':
            return false; // No approval rights
        default:
            return false;
    }
}
```

---

## PHASE 3: MIGRATION STRATEGY

### 3.1 Non-Destructive Approach

1. **Create new RBAC tables** (does not affect existing data)
2. **Seed roles** into new tables
3. **Auto-map users** using heuristics
4. **Create permission functions** in separate file
5. **Test functions independently** without affecting existing code
6. **Gradual rollout** after testing

### 3.2 Rollback Plan

- Drop RBAC tables if needed
- No changes to existing tables
- No changes to existing permission logic
- Safe to revert at any time

---

## PHASE 4: TESTING REQUIREMENTS

### 4.1 Test Cases

| Test Case | Role | Expected Behavior |
|-----------|------|-------------------|
| 1 | ADMIN | Can view all risks |
| 2 | RISK_MANAGER | Can view all risks |
| 3 | CENTER_DIRECTOR | Can only view risks in assigned center |
| 4 | DEPARTMENT_HEAD | Can only view risks in assigned team |
| 5 | RISK_COORDINATOR | Can view/edit team risks, cannot approve |
| 6 | ADMIN | Can approve any level |
| 7 | CENTER_DIRECTOR | Can only approve Level 2 for own center |
| 8 | DEPARTMENT_HEAD | Can only approve Level 1 for own team risks |
| 9 | RISK_COORDINATOR | Cannot approve any level |

### 4.2 Logging Requirements

Log the following for each permission check:
- User ID
- User Role
- User Scope
- Resource being accessed
- Permission type (view/edit/approve)
- Result (allow/deny)
- Timestamp

---

## SUMMARY

### Current State
- Dual permission systems (legacy + modern)
- Admin override pattern
- Manager-based hierarchy
- Direct user ID assignments for leadership roles
- Reviewer-based approval system

### Proposed State
- Unified RBAC model with 5 roles
- Role-based scope (GLOBAL/CENTER/TEAM)
- Safe migration path
- No data destruction
- Independent testing before rollout

### Next Steps
1. Create RBAC tables
2. Seed roles
3. Implement auto-mapping logic
4. Create permission functions
5. Develop test suite
6. Execute tests
7. Analyze results
8. Plan gradual rollout
