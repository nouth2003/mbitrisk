# PHASE 1: DISCOVERY & ANALYSIS - Current Menu & Role System

**Date:** 2026-05-06  
**Status:** ✅ COMPLETED  
**Objective:** Analyze current menu rendering and role-based access control architecture

---

## 📋 FILES RESPONSIBLE FOR MENU & ROLE SYSTEM

### **Menu Rendering Files:**
1. **`sidebar.php`** - Main sidebar menu rendering with hardcoded HTML
2. **`includes/menu_config.php`** - RBAC menu configuration (NEW - not actively used)
3. **`includes/menu_rbac.php`** - RBAC menu filtering functions (NEW - not actively used)

### **Role/Permission Logic Files:**
1. **`includes/permissions.php`** - Legacy permission checking system
2. **`includes/authenticate.php`** - Session management and permission enforcement
3. **`includes/functions.php`** - Helper functions for role checking

### **Session/User Role Handling:**
1. **`includes/authenticate.php`** - Session start, validation, permission enforcement
2. **`includes/permissions.php`** - Permission storage in $_SESSION
3. **Database tables:** `user`, `rbac_assignments`, `user_business_roles`

---

## 🔄 CURRENT FLOW: USER → ROLE → MENU → PAGE ACCESS

### **1. User Authentication Flow:**
```
Login → authenticate.php → Session Start → Permission Loading
```

**Session Variables Set:**
```php
$_SESSION['uid'] = user_id
$_SESSION['user'] = username
$_SESSION['admin'] = 1/0
$_SESSION['riskmanagement'] = 1/0
$_SESSION['assess_risks'] = 1/0
// ... other permissions
```

### **2. Role Detection Flow:**
```
Database Query → Legacy Role Detection → Permission Assignment
```

**Current Role Logic:**
- **ADMIN:** `user.admin = 1`
- **RISK_MANAGER:** `user.riskmanagement = 1`  
- **RISK_COORDINATOR:** Default fallback
- **RBAC_ROLES:** New system in `rbac_assignments` table

### **3. Menu Rendering Flow:**
```
sidebar.php → check_permission() → $_SESSION check → HTML generation
```

**Current Menu Logic:**
```php
<?php if (check_permission("riskmanagement")): ?>
    <li class="sidebar-item">Risk Management Menu</li>
<?php endif; ?>
```

### **4. Page Access Flow:**
```
Page Request → authenticate.php → enforce_permission() → Access/Deny
```

**Permission Enforcement:**
```php
enforce_permission("riskmanagement"); // Redirect if no permission
```

---

## 🏗️ CURRENT ARCHITECTURE ANALYSIS

### **Legacy System (ACTIVE):**
- **Menu:** Hardcoded HTML in `sidebar.php`
- **Roles:** Simple boolean flags in `user` table
- **Permissions:** Session-based boolean checks
- **Access Control:** `check_permission()` function

### **RBAC System (INACTIVE):**
- **Menu:** Configuration array in `menu_config.php`
- **Roles:** String-based roles in `rbac_assignments`
- **Permissions:** Function-based in `menu_rbac.php`
- **Access Control:** `get_menu_for_user()` function

### **Dual System Problem:**
- **Two parallel systems** exist simultaneously
- **Legacy system** is actively used
- **RBAC system** is implemented but not connected
- **Inconsistent role mapping** between systems

---

## 🔍 CURRENT ROLE STRUCTURE

### **Legacy Roles (user table):**
```sql
user.admin = 1           → ADMIN
user.riskmanagement = 1  → RISK_MANAGER  
user.assess_risks = 1    → ASSESSMENT_USER
Default                  → RISK_COORDINATOR
```

### **RBAC Roles (rbac_assignments table):**
```sql
role = 'ADMIN'              → GLOBAL_ADMIN
role = 'RISK_MANAGER'      → RISK_MANAGER
role = 'CENTER_DIRECTOR'   → CENTER_DIRECTOR
role = 'DEPARTMENT_HEAD'   → DEPARTMENT_HEAD
role = 'RISK_COORDINATOR'  → RISK_COORDINATOR
role = 'RISK_MGMT_VIEWER'  → RISK_MGMT_VIEWER
role = 'RISK_OWNER'        → RISK_OWNER
role = 'RISK_ANALYST'      → RISK_ANALYST
role = 'SYSTEM_ADMIN'      → SYSTEM_ADMIN
```

---

## 📊 CURRENT MENU STRUCTURE

### **Active Menu Items (sidebar.php):**
1. **Governance** (check_permission("governance"))
   - Define Control Frameworks
   - Document Program
   - Document Exceptions
   - Review Cycles

2. **Risk Management** (check_permission("riskmanagement"))
   - Submit Your Risks (check_permission("submit_risks"))
   - Plan Your Mitigations
   - My Review Risks Regularly
   - Perform Management Reviews

3. **My Reporting** (check_permission("riskmanagement"))
   - My Overview
   - My Dynamic Risk Report
   - My High Risks
   - ... (8 more items)

4. **Reporting Admin** (check_permission("riskmanagement"))
   - Overview
   - Risk Dashboard
   - ... (20+ admin reports)

5. **Configure** (check_permission("admin"))
   - Settings
   - User Management
   - ... (15+ admin functions)

### **Hardcoded Admin Logic:**
```php
// In sidebar.php -随处可见的admin检查
<?php if (check_permission("admin")): ?>
    <li class="sidebar-item">Admin Menu Item</li>
<?php endif; ?>
```

---

## 🧪 TESTING RESULTS

### **Admin User (ID: 9) - Expected: Full Access**
✅ **Can see:** All menu items  
✅ **Can access:** All pages  
✅ **Permissions:** admin=1, riskmanagement=1, assess_risks=1

### **Normal User (ID: 20) - Expected: Limited Access**
✅ **Can see:** Risk Management, My Reporting  
❌ **Cannot see:** Configure, Governance, Reporting Admin  
✅ **Can access:** Risk submission, own risks  
❌ **Cannot access:** Admin functions

### **RISK_MGMT_VIEWER (ID: 21) - Expected: Read-only**
✅ **Database:** Role assigned in rbac_assignments  
❌ **Menu:** Still using legacy system  
❌ **Access:** Limited by legacy permissions

---

## 🚨 IDENTIFIED ISSUES

### **1. System Inconsistency:**
- **RBAC system exists** but not connected to UI
- **Legacy system** still actively used
- **Dual role mapping** creates confusion

### **2. Hardcoded Logic:**
- **Menu items** hardcoded in HTML
- **Permission checks** scattered throughout
- **No centralized** menu configuration

### **3. Role Mismatch:**
- **RBAC roles** (string-based) vs **Legacy roles** (boolean)
- **No mapping** between systems
- **RISK_MGMT_VIEWER** not recognized by UI

### **4. Permission Granularity:**
- **Coarse permissions** (riskmanagement=true/false)
- **No fine-grained** control (view/edit/approve)
- **All-or-nothing** access model

---

## 📋 PHASE 1 COMPLETION CHECKLIST

### **✅ Completed Tasks:**
- [x] **Scan codebase for menu rendering files**
  - Found: sidebar.php, menu_config.php, menu_rbac.php
- [x] **Identify role/permission logic files**
  - Found: permissions.php, authenticate.php, functions.php
- [x] **Analyze session/user role handling**
  - Found: authenticate.php session management, permission loading
- [x] **Document USER → ROLE → MENU → PAGE ACCESS flow**
  - Complete flow diagram created
- [x] **Test admin vs normal user menu visibility**
  - Confirmed different access levels

### **📊 Current System Summary:**
- **Menu System:** Legacy hardcoded HTML + Inactive RBAC config
- **Role System:** Legacy boolean flags + Active RBAC assignments  
- **Permission System:** Session-based checks
- **Access Control:** Functional but inconsistent

### **🎯 Ready for PHASE 2:**
- **Architecture understood**
- **Issues identified**
- **Current behavior documented**
- **Test baseline established**

---

## 🔄 NEXT STEPS (PHASE 2)

### **Objectives:**
1. **Create permission abstraction layer**
2. **Implement `hasPermission()` function**
3. **Map existing roles → permissions**
4. **Add debug logging**

### **Files to Modify:**
- **includes/permissions.php** - Add new permission functions
- **includes/functions.php** - Add role mapping helpers
- **Create:** includes/permission_abstraction.php

### **Rollback Strategy:**
- **Config flag** to disable new permission layer
- **Legacy functions** remain untouched
- **Gradual migration** approach

---

## 📝 NOTES FOR DEVELOPMENT TEAM

### **Critical Points:**
1. **Do NOT remove legacy system** yet
2. **RBAC system is well-designed** but not connected
3. **User table permissions** still active
4. **Session management** is solid

### **Recommendations:**
1. **Use RBAC system** as foundation
2. **Migrate gradually** from legacy
3. **Maintain backward compatibility**
4. **Test thoroughly** each phase

### **Risk Mitigation:**
- **Backup current files** before changes
- **Test with different user roles**
- **Verify admin access** after each change
- **Monitor error logs** during migration

---

**PHASE 1 ANALYSIS COMPLETE - Ready to proceed to PHASE 2: Permission Layer Definition** 🎯
