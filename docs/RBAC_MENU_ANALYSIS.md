# 🔍 RBAC Menu Analysis - sidebar.php

## 📋 Current Implementation Analysis

### **🎯 Permission Check Functions Used**

#### **1. check_permission() function:**
```php
if (check_permission("governance")){ 
if (check_permission("riskmanagement")){ 
```

#### **2. Session-based checks:**
```php
if (isset($_SESSION["admin"]) && $_SESSION["admin"] == "1") { 
if(!empty($_SESSION['compliance'])) { 
if(!empty($_SESSION['governance']))
```

#### **3. Extra module checks:**
```php
if (organizational_hierarchy_extra()) { 
if (import_export_extra()) { 
if (assessments_extra()) { 
```

## 🏗️ Current Menu Structure

### **1. Governance Menu**
```php
<?php if (check_permission("governance")){ ?>
    <li class="sidebar-item <?= ($active_sidebar_menu =="Governance")?'selected':''; ?>">
        <a class="sidebar-link has-arrow waves-effect waves-dark">
            <i class="fas fa-gavel"></i>
            <span><?= $lang['Governance'];?></span>
        </a>
        <ul class="collapse first-level">
            <li><a href="../governance/index.php"><?= $lang['DefineControlFrameworks'];?></a></li>
            <li><a href="../governance/documentation.php"><?= $lang['DocumentProgram'];?></a></li>
            <li><a href="../governance/document_exceptions.php"><?= $lang['DocumentExceptions'];?></a></li>
            <li><a href="../governance/review_cycles.php"><?= $lang['ReviewCycles'];?></a></li>
        </ul>
    </li>
<?php } ?>
```

### **2. Risk Management Menu**
```php
<?php if (check_permission("riskmanagement")){ ?>
    <li class="sidebar-item <?= ($active_sidebar_menu =="RiskManagement")?'selected':''; ?>">
        <a class="sidebar-link has-arrow waves-effect waves-dark">
            <i class="fas fa-shield-alt"></i>
            <span><?= $lang['RiskManagement'];?></span>
        </a>
        <ul class="collapse first-level">
            <?php if (check_permission("riskmanagement") && check_permission("submit_risks")): ?>
                <li><a href="../management/index.php"><?= $lang['SubmitYourRisks'];?></a></li>
            <?php endif; ?>
            <li><a href="../management/my_plan_mitigations.php"><?= $lang['PlanYourMitigations'];?></a></li>
            <li><a href="../management/my_review_risks.php"><?= $lang['MyReviewRisksRegularly'];?></a></li>
            <li><a href="../management/my_management_review.php"><?= $lang['PerformManagementReviews'];?></a></li>
        </ul>
    </li>
<?php } ?>
```

### **3. My Reporting Menu**
```php
<li class="sidebar-item">
    <a class="sidebar-link has-arrow waves-effect waves-dark">
        <i class="fas fa-chart-bar"></i>
        <span><?= $lang['MyReporting'];?></span>
    </a>
    <ul class="collapse first-level">
        <!-- No permission checks - visible to all authenticated users -->
        <li><a href="../reports/index.php"><?= $lang['MyOverview'];?></a></li>
        <li><a href="../reports/dynamic_my_risk_report.php"><?= $lang['MyDynamicRiskReport'];?></a></li>
        <li><a href="../reports/my_high.php"><?= $lang['MyHigh'];?></a></li>
        <!-- ... more items ... -->
    </ul>
</li>
```

### **4. Admin Menu**
```php
<?php if (isset($_SESSION["admin"]) && $_SESSION["admin"] == "1") { ?>
    <li class="sidebar-item">
        <a class="sidebar-link has-arrow waves-effect waves-dark">
            <i class="fas fa-cog"></i>
            <span><?= $lang['Configure'];?></span>
        </a>
        <ul class="collapse first-level">
            <li><a href="../admin/index.php"><?= $lang['Settings'];?></a></li>
            <li><a href="../admin/risk_catalog.php"><?= $lang['RiskAndThreatCatalog'];?></a></li>
            <li><a href="../admin/configure_risk_formula.php"><?= $lang['ConfigureRiskFormula'];?></a></li>
            <!-- ... more admin items ... -->
        </ul>
    </li>
<?php } ?>
```

## 🔍 Current RBAC Issues

### **❌ Mixed Permission Systems:**
1. **Legacy session checks:** `$_SESSION["admin"] == "1"`
2. **Modern permission checks:** `check_permission("governance")`
3. **Session feature flags:** `$_SESSION['compliance']`, `$_SESSION['governance']`
4. **Extra module checks:** `organizational_hierarchy_extra()`

### **❌ Inconsistent Access Control:**
- **My Reporting** menu has **no permission checks**
- **Risk Management** uses **dual permission checks**
- **Admin menu** uses **hardcoded admin flag**
- **Feature modules** use **different check methods**

### **❌ Menu Structure Problems:**
- **Hardcoded role names** in permission checks
- **No hierarchical menu management**
- **Scattered permission logic** throughout sidebar
- **No central RBAC configuration**

## 🛠️ Proposed RBAC Refactor

### **1. Centralized Permission System:**
```php
// New RBAC helper functions
function has_permission($permission, $scope = null) {
    return check_rbac_permission($_SESSION['uid'], $permission, $scope);
}

function can_access_menu($menu_item) {
    $menu_permissions = [
        'governance' => ['governance'],
        'risk_management' => ['riskmanagement'],
        'my_reporting' => [], // All authenticated users
        'admin' => ['admin'],
        'compliance_reporting' => ['compliance'],
        'governance_reporting' => ['governance']
    ];
    
    return has_any_permission($menu_permissions[$menu_item] ?? []);
}
```

### **2. Menu Configuration Array:**
```php
$menu_config = [
    'governance' => [
        'title' => 'Governance',
        'icon' => 'fas fa-gavel',
        'permissions' => ['governance'],
        'items' => [
            'define_frameworks' => [
                'title' => 'DefineControlFrameworks',
                'url' => '../governance/index.php',
                'permissions' => ['governance']
            ],
            'document_program' => [
                'title' => 'DocumentProgram', 
                'url' => '../governance/documentation.php',
                'permissions' => ['governance']
            ]
        ]
    ]
]
```

### **3. Dynamic Menu Rendering:**
```php
function render_menu_section($section_key, $config) {
    if (!can_access_menu($section_key)) {
        return '';
    }
    
    $html = '<li class="sidebar-item">';
    $html .= '<a class="sidebar-link has-arrow waves-effect waves-dark">';
    $html .= '<i class="' . $config['icon'] . '"></i>';
    $html .= '<span>' . $lang[$config['title']] . '</span>';
    $html .= '</a>';
    
    if (!empty($config['items'])) {
        $html .= '<ul class="collapse first-level">';
        foreach ($config['items'] as $item) {
            if (can_access_menu_item($item)) {
                $html .= render_menu_item($item);
            }
        }
        $html .= '</ul>';
    }
    
    $html .= '</li>';
    return $html;
}
```

### **4. Permission Hierarchy:**
```php
$permission_hierarchy = [
    'admin' => [
        'inherits' => [],
        'permissions' => ['*'] // All permissions
    ],
    'governance' => [
        'inherits' => ['authenticated'],
        'permissions' => ['governance', 'view_governance_reports']
    ],
    'risk_management' => [
        'inherits' => ['authenticated'],
        'permissions' => ['riskmanagement', 'submit_risks', 'view_reports']
    ],
    'authenticated' => [
        'inherits' => [],
        'permissions' => ['my_reporting', 'view_own_risks']
    ]
];
```

## 🎯 Refactoring Benefits

### **✅ Consistent Permission System:**
- Single source of truth for permissions
- Hierarchical permission inheritance
- Centralized permission checking

### **✅ Maintainable Menu Structure:**
- Configuration-based menu definition
- Easy to add new menu items
- Consistent rendering logic

### **✅ Better Security:**
- No hardcoded role checks
- Proper permission inheritance
- Centralized access control

### **✅ Improved Developer Experience:**
- Clear permission structure
- Easy to debug access issues
- Consistent API for menu access

## 📝 Implementation Steps

### **Phase 1: Create RBAC Foundation**
1. Create centralized permission helper functions
2. Define menu configuration arrays
3. Implement dynamic menu rendering

### **Phase 2: Migrate Existing Menus**
1. Convert Governance menu to new system
2. Convert Risk Management menu
3. Convert Admin menu
4. Update My Reporting menu

### **Phase 3: Cleanup and Testing**
1. Remove old permission checks
2. Test all menu access scenarios
3. Update documentation

---

**This refactor will provide a consistent, maintainable, and secure RBAC system for the sidebar menu.**
