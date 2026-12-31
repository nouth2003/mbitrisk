# Center, Team, Prefix, RBAC, Risk, Review Cycle Unification Plan

## Overview
Unify Center, Team, Prefix, RBAC, Risk, and Review Cycle into one consistent model with a single source of truth.

## Expected Result
- Single source of truth = CENTER
- TEAM inherits CENTER
- RISK inherits TEAM + CENTER
- PREFIX derived from CENTER
- RBAC uses SCOPE
- REVIEW uses TEAM + CENTER

NO DUPLICATE LOGIC
NO MANUAL MAPPING
NO INCONSISTENCY

---

## Phase 1 — CENTER

### Database Changes
**File:** `docs/phase1_centers_prefix.sql`

1. Create `centers` table with prefix column
   - id (INT AUTO_INCREMENT PRIMARY KEY)
   - name (VARCHAR(255) NOT NULL)
   - prefix (VARCHAR(20) UNIQUE NULL)
   - director_user_id (INT NULL)
   - created_at (TIMESTAMP DEFAULT CURRENT_TIMESTAMP)

2. Migrate data from `review_cycle_centers` to `centers`
   - Copy id → id
   - Copy name → name
   - Copy center_director_user_id → director_user_id

3. Add prefix to centers (manual entry needed)
   - Business requirement: Define unique prefix for each center
   - Example: UPDATE centers SET prefix='SEC' WHERE name='Security Center';

4. Remove `prefix_id` column from `risks` table
   - ALTER TABLE risks DROP COLUMN prefix_id;

5. Remove `risk_prefixes` table
   - DROP TABLE IF EXISTS risk_prefixes;

### Status
- ✅ Migration script created
- ⏳ Manual prefix assignment needed
- ⏳ Execute migration script

---

## Phase 2 — TEAM

### Database Changes
**File:** `docs/phase2_teams_center_id.sql`

1. Add `center_id` column to `team` table
   - ALTER TABLE team ADD COLUMN center_id INT NULL;

2. Add foreign key constraint
   - ALTER TABLE team ADD CONSTRAINT fk_team_center FOREIGN KEY (center_id) REFERENCES centers(id) ON DELETE SET NULL;

3. Add index for center_id
   - ALTER TABLE team ADD INDEX idx_center_id (center_id);

4. Backfill center_id for existing teams
   - Business rule needed: How to assign teams to centers?
   - Example: Based on team_leader_user_id's center assignment
   - Example: Based on team name patterns

### Status
- ✅ Migration script created
- ⏳ Define backfill business rules
- ⏳ Execute migration script

---

## Phase 3 — RISK

### Database Changes
**File:** `docs/phase3_risks_center_team.sql`

1. Add `center_id` column to `risks` table
   - ALTER TABLE risks ADD COLUMN center_id INT NULL;

2. Add `team_id` column to `risks` table
   - ALTER TABLE risks ADD COLUMN team_id INT NULL;

3. Add foreign key constraints
   - ALTER TABLE risks ADD CONSTRAINT fk_risk_center FOREIGN KEY (center_id) REFERENCES centers(id) ON DELETE SET NULL;
   - ALTER TABLE risks ADD CONSTRAINT fk_risk_team FOREIGN KEY (team_id) REFERENCES team(value) ON DELETE SET NULL;

4. Add indexes
   - ALTER TABLE risks ADD INDEX idx_center_id (center_id);
   - ALTER TABLE risks ADD INDEX idx_team_id (team_id);

5. Backfill center_id and team_id for existing risks
   - Business rule needed: How to assign center_id and team_id?
   - Example: Use owner's team assignment
   - UPDATE risks r JOIN user u ON r.owner = u.value SET r.team_id = u.team, r.center_id = (SELECT center_id FROM team WHERE value = u.team);

6. Update risk_code logic
   - New logic: risk_code = center.prefix + '-' + risk.id
   - Requires trigger or application-level logic
   - UPDATE risks r JOIN centers c ON r.center_id = c.id SET r.risk_code = CONCAT(c.prefix, '-', r.id) WHERE c.prefix IS NOT NULL;

### Status
- ✅ Migration script created
- ⏳ Define backfill business rules
- ⏳ Implement risk_code auto-generation (trigger or application logic)
- ⏳ Execute migration script

---

## Phase 4 — USER SCOPE

### Application Changes
**File:** `includes/rbac_scope.php` (already implemented)

### Rules
- **GLOBAL** → no filter (condition = "1=1")
- **CENTER** → filter center_id (condition = "center_id = ?")
- **TEAM** → filter team_id (condition = "team_id = ?")

### Implementation
The `build_scope_condition($user_id)` function already implements these rules:
- Returns SQL condition and parameters based on user's scope_type
- Falls back to legacy scope condition if no RBAC scope assigned

### Status
- ✅ Already implemented in rbac_scope.php
- ⏳ Test and verify

---

## Phase 5 — IMPORT

### Application Changes
**File:** `governance/import_risks.php`

### Required Changes

1. **Require team_id in import**
   - Already exists in column 4 of import template
   - Add validation: team_id must not be empty

2. **Auto derive center_id from team**
   - After getting team_id from import, query team.center_id
   - Set risks.center_id = team.center_id
   - Add validation: team must have center_id assigned

3. **Auto generate risk_code**
   - Remove prefix_id handling (Phase 1 removed risk_prefixes table)
   - After risk insertion, generate risk_code = center.prefix + '-' + risk.id
   - Update risk.risk_code with generated value
   - Or use database trigger to auto-generate on insert

### Code Changes Needed

```php
// After submit_risk() call, get the inserted risk_id
$last_insert_id = submit_risk(...);

// Get center_id from team
$team_center_id = get_team_center_id($team);

// Update risk with center_id
$stmt = $db->prepare("UPDATE risks SET center_id = ? WHERE id = ?");
$stmt->execute([$team_center_id, $last_insert_id]);

// Generate risk_code
$center_prefix = get_center_prefix($team_center_id);
$risk_code = $center_prefix . '-' . $last_insert_id;

// Update risk with risk_code
$stmt = $db->prepare("UPDATE risks SET risk_code = ? WHERE id = ?");
$stmt->execute([$risk_code, $last_insert_id]);
```

### Status
- ⏳ Modify import_risks.php
- ⏳ Test import functionality
- ⏳ Update import template documentation

---

## Phase 6 — REVIEW CYCLE

### Database Changes

1. Add `center_id` to review cycles
   - ALTER TABLE risk_review_cycles ADD COLUMN center_id INT NULL;
   - ALTER TABLE risk_review_cycles ADD CONSTRAINT fk_cycle_center FOREIGN KEY (center_id) REFERENCES centers(id) ON DELETE SET NULL;

2. Implement approval levels
   - **Level 1**: Team-based approval (team_leader_user_id from team table)
   - **Level 2**: Center-based approval (director_user_id from centers table)

### Application Changes

1. Update review cycle creation to include center_id
   - Auto-derive center_id from team.center_id
   - Require center_id for all review cycles

2. Update approval logic
   - Level 1 approval: Check team_leader_user_id
   - Level 2 approval: Check director_user_id from centers table

### Status
- ⏳ Create migration script
- ⏳ Modify review cycle creation logic
- ⏳ Update approval workflow

---

## Phase 7 — REMOVE OLD LOGIC

### Application Changes

1. **Remove manager-based access logic**
   - Remove checks for `manager` column in user table
   - Remove manager-based filtering in risk queries
   - Use RBAC scope filtering instead

2. **Remove prefix mapping logic**
   - Remove prefix_id handling in risk submission
   - Remove risk_prefixes table lookups
   - Remove get_risk_prefix_by_code() function calls

3. **Remove manual risk code input**
   - Remove risk_code column from import templates
   - Remove manual risk_code input in risk submission forms
   - Risk code should be auto-generated only

### Files to Update
- `includes/functions.php` - Remove prefix-related functions
- `governance/import_risks.php` - Remove prefix_id handling
- `management/index.php` - Remove manual risk_code input
- All files that reference `manager` column

### Status
- ⏳ Identify all files with manager-based logic
- ⏳ Identify all files with prefix logic
- ⏳ Remove old logic
- ⏳ Test all affected functionality

---

## Phase 8 — VALIDATION

### Database Validation

1. **Validate all risks have team_id and center_id**
   ```sql
   SELECT COUNT(*) FROM risks WHERE team_id IS NULL;
   SELECT COUNT(*) FROM risks WHERE center_id IS NULL;
   ```
   - Should return 0 for both queries

2. **Validate center_id matches team.center_id**
   ```sql
   SELECT r.id, r.team_id, r.center_id, t.center_id as team_center_id
   FROM risks r
   JOIN team t ON r.team_id = t.value
   WHERE r.center_id != t.center_id;
   ```
   - Should return 0 rows

3. **Validate all teams have center_id**
   ```sql
   SELECT COUNT(*) FROM team WHERE center_id IS NULL;
   ```
   - Should return 0

4. **Validate all centers have prefix**
   ```sql
   SELECT COUNT(*) FROM centers WHERE prefix IS NULL;
   ```
   - Should return 0 (or define which centers can have NULL prefix)

### Application Validation

1. **Test RBAC scope filtering**
   - Test GLOBAL scope: Should see all risks
   - Test CENTER scope: Should only see risks from assigned center
   - Test TEAM scope: Should only see risks from assigned team

2. **Test risk code generation**
   - Create new risk, verify risk_code = center.prefix + '-' + risk.id
   - Test with different centers

3. **Test import functionality**
   - Import risks with team_id
   - Verify center_id is auto-derived
   - Verify risk_code is auto-generated

### Status
- ⏳ Execute database validation queries
- ⏳ Fix any validation errors
- ⏳ Test RBAC scope filtering
- ⏳ Test risk code generation
- ⏳ Test import functionality

---

## Migration Execution Order

1. **Execute Phase 1 migration** (`docs/phase1_centers_prefix.sql`)
   - Create centers table
   - Migrate data from review_cycle_centers
   - Manually assign prefixes to centers
   - Remove prefix_id from risks
   - Remove risk_prefixes table

2. **Execute Phase 2 migration** (`docs/phase2_teams_center_id.sql`)
   - Add center_id to team table
   - Add foreign key and index
   - Backfill center_id for existing teams

3. **Execute Phase 3 migration** (`docs/phase3_risks_center_team.sql`)
   - Add center_id and team_id to risks table
   - Add foreign keys and indexes
   - Backfill center_id and team_id for existing risks
   - Update risk_code logic

4. **Implement Phase 5 application changes**
   - Modify import_risks.php
   - Test import functionality

5. **Execute Phase 6 migration** (create script)
   - Add center_id to review cycles
   - Update approval logic

6. **Execute Phase 7 cleanup**
   - Remove manager-based logic
   - Remove prefix mapping logic
   - Remove manual risk code input

7. **Execute Phase 8 validation**
   - Run database validation queries
   - Test application functionality
   - Fix any issues

---

## Rollback Plan

If issues arise during migration:

1. **Database Rollback**
   - Restore from backup before migration
   - Keep backup of old risk_prefixes data if needed

2. **Application Rollback**
   - Keep git commits for application changes
   - Can revert individual phases if needed

---

## Notes

- **Backup First**: Always backup database before executing migrations
- **Test Environment**: Test migrations in staging environment first
- **Data Integrity**: Validate data after each phase
- **User Communication**: Inform users of changes to import templates and workflows
