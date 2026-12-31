# Review Cycles Page Documentation

## File Location
`/Users/code_prj/mbrisk/code-mbrisk/governance/review_cycles.php`

## Overview
This page manages the review cycles display and creation functionality within the governance module.

## Dependencies
- `../includes/renderutils.php` - Header and sidebar rendering utilities
- `../includes/review_cycles_display.php` - Review cycles display functions

## Global Variables
- `$lang` - Language array for translations
- `$escaper` - HTML escaping utility

## Code Structure

### 1. Initial Setup (Lines 1-12)
```php
// Mozilla Public License v2.0
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(permissions: ['check_governance' => true]);
require_once(realpath(__DIR__ . '/../includes/review_cycles_display.php'));
```
- Renders page header and sidebar with governance permission check
- Includes review cycles display functionality

### 2. Form Submission Handling (Lines 14-21)
```php
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['create_cycle'])) {
        handle_create_cycle_post();
    } elseif (isset($_POST['delete_cycle'])) {
        handle_delete_cycle_post();
    }
}
```
Handles two POST actions:
- **create_cycle**: Creates a new review cycle
- **delete_cycle**: Deletes an existing review cycle

### 3. Filter Parameters (Lines 23-28)
```php
$filter_year = get_param("GET", "year", "");
$filter_status = get_param("GET", "status", "");
$filters = [];
if ($filter_year) $filters['year'] = (int)$filter_year;
if ($filter_status) $filters['status'] = $filter_status;
```
Retrieves and processes filter parameters:
- **year**: Integer filter for review cycle year
- **status**: String filter for review cycle status

### 4. Data Retrieval (Line 30)
```php
$cycles = get_review_cycles($filters);
```
Fetches review cycles based on applied filters.

### 5. UI Rendering (Lines 33-50)
```php
<div class="row">
    <div class="col-12 mt-2">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h4><i class="fas fa-clipboard-check"></i> <?= $escaper->escapeHtml($lang['ReviewCycles'] ?? 'Review Cycles') ?></h4>
                <?php if ((isset($_SESSION['admin']) && $_SESSION['admin'] == 1) || has_permission('review_cycle_create')): ?>
                <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#createCycleModal">
                    <i class="fas fa-plus"></i> New Review Cycle
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?= render_cycles_filter_form($filter_year, $filter_status) ?>
                <?= render_cycles_list_table($cycles) ?>
            </div>
        </div>
    </div>
</div>
```
Renders:
- Card with header showing "Review Cycles" title
- "New Review Cycle" button (only visible to admins or users with `review_cycle_create` permission)
- Filter form for year and status
- Table listing review cycles

### 6. Create Cycle Modal (Lines 52-54)
```php
<?php if ((isset($_SESSION['admin']) && $_SESSION['admin'] == 1) || has_permission('review_cycle_create')): ?>
<?= render_create_cycle_modal() ?>
<?php endif; ?>
```
Renders modal for creating new review cycles (permission-based).

### 7. Footer Rendering (Lines 56-58)
```php
render_footer();
```
Renders page footer.

## Functions Used (from review_cycles_display.php)
- `handle_create_cycle_post()` - Handles creation form submission
- `handle_delete_cycle_post()` - Handles deletion form submission
- `get_review_cycles($filters)` - Retrieves filtered review cycles
- `render_cycles_filter_form($year, $status)` - Renders filter form
- `render_cycles_list_table($cycles)` - Renders cycles table
- `render_create_cycle_modal()` - Renders creation modal

## Permissions Required
- **View**: Governance permission (`check_governance`)
- **Create**: Admin status OR `review_cycle_create` permission

## Approval Workflow (2-Level System)

The review cycle uses a 2-level approval workflow:

### Level 1 - Team Leader Review (Department Review)
- **Status**: `Level1 Reviewing`
- **Multiple approval records** per cycle (one approval per risk per team leader)
- Each team leader reviews risks assigned to their team
- When all Level 1 approvals are complete (Approved), the cycle advances to Level 2
- If any Level 1 approval is Rejected, the entire cycle is rejected

### Level 2 - Center Director Approval
- **Status**: `Waiting Level2`
- **Single approval record** per cycle (risk_id = 0)
- Assigned to the Center Director of the cycle's center
- Final approval that locks the cycle and creates an immutable snapshot
- If Level 2 is Approved: cycle status becomes `Approved`, risks are locked
- If Level 2 is Rejected: cycle status becomes `Rejected`

### Approval Status Flow
```
Draft → Submitted → Level1 Reviewing → Waiting Level2 → Approved
                                    ↓
                                 Rejected
```

### Key Functions (from review_cycles.php)
- `create_level1_approvals($cycle_id)` - Creates Level 1 approval records for each risk/team leader
- `create_level2_approval($cycle_id)` - Creates Level 2 approval record for Center Director
- `check_level1_gate($cycle_id)` - Checks if all Level 1 approvals are complete
- `process_approval_action($approval_id, $action, $comment)` - Handles approve/reject actions
- `get_cycle_approval_summary($cycle_id)` - Returns all approval records grouped by level

## Notes for Editing
- The page uses Bootstrap classes for styling
- All user-facing text should use the `$lang` array for internationalization
- Permission checks are performed before showing create/delete functionality
- Filters are optional - the page works without any filters applied

---

# UI Interface Documentation

## Page 1: Review Cycles List (`review_cycles.php`)

### Layout Structure
```
┌─────────────────────────────────────────────────────────────┐
│ Header + Sidebar (Governance permission check)              │
├─────────────────────────────────────────────────────────────┤
│ Card: Review Cycles                                         │
│ ├─ Header                                                  │
│ │  ├─ Title: "Review Cycles" with clipboard icon          │
│ │  └─ Button: "New Review Cycle" (admin/permission-based) │
│ ├─ Body                                                   │
│ │  ├─ Filter Form (Year + Status dropdowns)              │
│ │  └─ List Table                                          │
│ └─ Create Cycle Modal (permission-based)                   │
└─────────────────────────────────────────────────────────────┘
```

### Filter Form
- **Year Dropdown**: Filter by year (2024 - current year + 1)
- **Status Dropdown**: Filter by status (Draft, Submitted, In Review, Approved, Rejected)
- **Filter Button**: Apply filters
- **Clear Button**: Reset filters

### List Table Columns
| Column | Width | Description |
|--------|-------|-------------|
| ID | 50px | Cycle ID |
| Cycle Name | 250px | Link to detail page |
| Center | 150px | Center name |
| Year | 80px | Year value |
| Risks | 80px | Badge showing risk count |
| Status | 120px | Status badge with color coding |
| Created | 180px | Username + timestamp |
| Approved | 180px | Approver + timestamp (if approved) |
| Actions | 120px | View button + Delete button (Draft only) |

### Status Badge Colors
- **Draft**: Gray (`bg-secondary`)
- **Submitted**: Yellow with bell animation (`bg-warning text-dark`)
- **Level1 Reviewing**: Blue with bell animation (`bg-info text-dark`)
- **Waiting Level2**: Primary blue (`bg-primary`)
- **Approved**: Green (`bg-success`)
- **Rejected**: Red (`bg-danger`)

### Create Cycle Modal
- **Cycle Name**: Text input (required)
- **Center**: Dropdown selection (required)
- **Year**: Number input (default: current year)
- **Framework**: Dropdown selection (optional)
- **Buttons**: Cancel, Create

---

## Page 2: Review Cycle Detail (`review_cycle_detail.php`)

### Layout Structure
```
┌─────────────────────────────────────────────────────────────┐
│ Header + Sidebar (Governance permission check)              │
├─────────────────────────────────────────────────────────────┤
│ Breadcrumb: Review Cycles > Cycle Name                      │
├─────────────────────────────────────────────────────────────┤
│ Card 1: Cycle Header                                        │
│ ├─ Header                                                  │
│ │  ├─ Title: Cycle Name + Status Badge                    │
│ │  └─ Action Buttons (status-dependent)                    │
│ └─ Body                                                   │
│    ├─ Draft Mode: Editable form (Name, Center, Year, Framework, Save)
│    └─ Other Modes: Read-only info display                 │
├─────────────────────────────────────────────────────────────┤
│ Card 2: Risks in Cycle                                     │
│ ├─ Header                                                  │
│ │  ├─ Title: "Risks in Cycle (count)"                     │
│ │  └─ Button: "Add Risks" (Draft only)                    │
│ ├─ Body                                                   │
│ │  ├─ Alert: Snapshot notice (Approved only)             │
│ │  └─ Risks Table (17 columns)                            │
│ └─ Add Risks Modal (Draft only)                           │
├─────────────────────────────────────────────────────────────┤
│ Card 3: Approval Workflow Panel                            │
│ ├─ Progress Bar (Level 1 & Level 2)                       │
│ ├─ Level 1: Team Leader Approvals Table                   │
│ └─ Level 2: Center Director Approval Table                 │
├─────────────────────────────────────────────────────────────┤
│ Card 4: Audit Log                                          │
│ └─ Table: Timestamp, Action, Description, User, IP         │
├─────────────────────────────────────────────────────────────┤
│ Modals: Approve Modal, Reject Modal                        │
└─────────────────────────────────────────────────────────────┘
```

### Cycle Action Buttons (Status-Dependent)
| Status | Buttons |
|--------|---------|
| **Draft** | "Submit for Review" - Submits for Level 1 review |
| **Level1 Reviewing** | Badge: "Level 1 — Department Review in Progress" (spinner) |
| **Waiting Level2** | Badge: "Waiting for Director Approval (Level 2)" (hourglass) |
| **Rejected** | "Return to Draft" - Returns to Draft status |
| **Approved** (Admin only) | "Admin Override: Unlock" - Unlocks cycle and returns to Draft |

### Cycle Info Display
**Draft Mode (Editable):**
- Cycle Name (text input)
- Center (dropdown)
- Year (readonly)
- Framework (dropdown)
- Save button

**Other Modes (Read-only):**
- Center, Year, Frameworks (comma-separated)
- Created: Username + timestamp
- Submitted: Timestamp (if submitted)
- Approved: Username, Role, Timestamp, Comment (if approved)

### Risks Table Columns (17 columns)
| Column | Description |
|--------|-------------|
| Risk Code | Link to risk detail page |
| Risk Name | Link to risk detail page |
| Category | Category name |
| Inherent L | Inherent Likelihood |
| Inherent I | Inherent Impact |
| Inherent Score | Color-coded (red ≥7, orange ≥4, green <4) |
| Risk Assessment | Truncated text (120 chars) |
| Current L | Current Likelihood |
| Current I | Current Impact |
| Current Score | Color-coded |
| Current Solution | Truncated text (120 chars) |
| Target L | Target Likelihood |
| Target I | Target Impact |
| Target Score | Color-coded |
| Security Requirements | Truncated text (120 chars) |
| Status | Badge (Closed/Open) |
| Remove | Button (Draft only) |

### Approval Workflow Panel

**Progress Bar Section:**
- **Level 1 Progress**: Shows X/Y Approved with progress bar
  - Green: All approved
  - Red: Any rejected
  - Yellow: In progress
- **Level 2 Progress**: Shows Approved/Pending/Waiting with progress bar
  - Green: Approved
  - Yellow: Pending
  - Gray: Waiting for Level 1

**Level 1 - Team Leader Approvals Table:**
| Column | Description |
|--------|-------------|
| Risk Code | Risk identifier |
| Risk Name | Risk subject |
| Team | Team name |
| Reviewer | Assigned team leader |
| Status | Badge (Approved/Rejected/Pending) |
| Comment | Reviewer's comment |
| Action | Approve/Reject buttons (if pending and assigned to current user) |

**Level 2 - Center Director Approval Table:**
| Column | Description |
|--------|-------------|
| Reviewer | Center Director name |
| Status | Badge (Approved/Rejected/Pending) |
| Comment | Reviewer's comment |
| Action | Approve/Reject buttons (if pending and assigned to current user) |

### Audit Log Table
| Column | Width | Description |
|--------|-------|-------------|
| Timestamp | 160px | Event timestamp |
| Action | 140px | Badge with action type |
| Description | - | Event description |
| User | 120px | Username |
| IP | 100px | IP address |

### Add Risks Modal
- **Search Input**: Filter by ID, risk code, name, or category
- **Select All/Deselect All**: Bulk selection buttons
- **Selected Count**: Shows number of selected risks
- **Table**: Available risks with checkboxes
  - Columns: Checkbox, ID, Risk Code, Risk Name, Category, Score, Status
- **Add Button**: Disabled until risks selected

### Approve Modal
- Warning message about snapshot creation
- Lists all risks that will be locked
- Approval Comment textarea (optional)
- Confirm Approval button

### Reject Modal
- Warning message about rejection
- Rejection Reason textarea (required)
- Reject button

### Risk Score Color Coding
- **Score ≥ 7**: Red, bold (`text-danger fw-bold`)
- **Score 4-6.9**: Orange, bold (`text-warning fw-bold`)
- **Score < 4**: Green (`text-success`)
- **No score**: Dash (—)
