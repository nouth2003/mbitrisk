# SimpleRisk RISK_MGMT_VIEWER Role Implementation

## Overview
This implementation creates a new "RISK_MGMT_VIEWER" (Risk Management Viewer) role for SimpleRisk that allows users to:
- View ALL risks in the system (bypassing team restrictions)
- Add comments to risks
- NOT modify, delete, or approve risks

## Files Modified

### 1. Database Schema Changes
**File**: `create_risk_mgmt_viewer_role.sql`
- Creates the new role in the `role` table
- Assigns appropriate permissions in `role_responsibilities` table
- Script is idempotent and can be run multiple times safely

### 2. Backend Logic Changes
**File**: `/Users/code_prj/mbrisk/code-mbrisk/includes/functions.php`
- Added `is_risk_mgmt_viewer_role()` function to check if user has the role
- Modified `check_risk_access_permission()` function to allow RISK_MGMT_VIEWER users to bypass team restrictions

### 3. UI Changes
**File**: `/Users/code_prj/mbrisk/code-mbrisk/management/partials/details.php`
- Hidden edit buttons for details, mitigation, and target risk tabs
- Added role check to prevent editing functionality

**File**: `/Users/code_prj/mbrisk/code-mbrisk/includes/display.php`
- Modified `view_top_table()` function to hide action buttons:
  - Edit Risk
  - Close Risk  
  - Plan Mitigation
  - Perform Review
  - Change Status
- Kept "Add Comment" button visible

## Permissions Assigned

### ALLOWED:
- `riskmanagement` - View all risks
- `comment_risk_management` - Add comments to risks

### DENIED (by omission):
- `modify_risks` - Edit risks
- `plan_mitigations` - Plan mitigations
- `close_risks` - Close risks
- Review permissions at all levels
- Any administrative permissions

## Installation Instructions

### Step 1: Execute SQL Script
```bash
# Navigate to SimpleRisk directory
cd /Users/code_prj/mbrisk/code-mbrisk

# Execute the SQL script (replace with your database credentials)
mysql -u your_username -p your_database < create_risk_mgmt_viewer_role.sql
```

### Step 2: Verify Role Creation
```sql
-- Check that the role was created
SELECT * FROM `role` WHERE `name` = 'RISK_MGMT_VIEWER';

-- Verify permissions
SELECT 
    r.name as role_name,
    p.key as permission_key,
    p.name as permission_name
FROM role r
JOIN role_responsibilities rr ON r.value = rr.role_id
JOIN permissions p ON rr.permission_id = p.id
WHERE r.name = 'RISK_MGMT_VIEWER';
```

### Step 3: Assign Role to Users
1. Log in as Administrator
2. Navigate to: Admin -> User Management
3. Edit desired users and assign the "RISK_MGMT_VIEWER" role
4. Or use the Role Management page to assign permissions directly

## Testing Instructions

### Test Case 1: Risk Viewing Access
1. Create a test user with RISK_MGMT_VIEWER role
2. Log in as the test user
3. Navigate to any risk (including risks from other teams)
4. **Expected**: Should be able to view all risks without access restrictions

### Test Case 2: Comment Functionality
1. While logged in as RISK_MGMT_VIEWER user
2. Open any risk detail page
3. Try to add a comment
4. **Expected**: Should be able to add comments successfully

### Test Case 3: Edit Restrictions
1. While logged in as RISK_MGMT_VIEWER user
2. Open any risk detail page
3. Check for the following buttons:
   - **Expected HIDDEN**: Edit Details, Edit Mitigation, Edit Target Risk
   - **Expected HIDDEN**: Edit Risk, Close Risk, Plan Mitigation, Perform Review, Change Status (from dropdown)
   - **Expected VISIBLE**: Add Comment button

### Test Case 4: Team Separation Bypass
1. If team separation is enabled
2. Log in as RISK_MGMT_VIEWER user
3. Try to access risks from other teams
4. **Expected**: Should be able to view all risks regardless of team assignment

### Test Case 5: API Access
1. Test API endpoints with RISK_MGMT_VIEWER user
2. **Expected**: Should be able to read risk data but not modify it

## Security Considerations

### What This Role CAN Do:
- View all risk details and scores
- Add comments to any risk
- Access risk reports and analytics
- View audit trails

### What This Role CANNOT Do:
- Edit any risk information
- Create new risks
- Delete risks
- Close or reopen risks
- Plan or modify mitigations
- Perform risk reviews
- Change risk status
- Manage users or teams
- Access administrative functions

## Idempotency

The SQL script is designed to be idempotent:
- Uses `INSERT IGNORE` to prevent duplicate role creation
- Clears and resets permissions each time to ensure consistency
- Can be safely run multiple times without side effects

## Troubleshooting

### Role Not Working
1. Verify the role exists in the database
2. Check that the user is assigned the role
3. Ensure permissions are correctly mapped
4. Clear session cache by logging out and back in

### Still Seeing Edit Buttons
1. Verify the `is_risk_mgmt_viewer_role()` function is working
2. Check browser cache
3. Ensure all modified files are correctly deployed

### Cannot View All Risks
1. Verify `check_risk_access_permission()` modification is in place
2. Check team separation settings
3. Test with a risk from a different team

## Rollback Plan

If needed, the role can be removed by:
```sql
-- Remove role permissions
DELETE FROM role_responsibilities WHERE role_id = (SELECT value FROM role WHERE name = 'RISK_MGMT_VIEWER');

-- Remove the role
DELETE FROM role WHERE name = 'RISK_MGMT_VIEWER';

-- Update users to default role
UPDATE user SET role_id = NULL WHERE role_id = (SELECT value FROM role WHERE name = 'RISK_MGMT_VIEWER');
```

## Compatibility

This implementation is compatible with:
- SimpleRisk versions using the role-based permission system
- Team separation extra (if enabled)
- Existing authentication and session management
- All current risk scoring methods

## Future Enhancements

Potential improvements for future versions:
1. Add role description field to database
2. Create more granular viewing permissions
3. Add audit logging for role-specific actions
4. Implement role-based dashboard customization
