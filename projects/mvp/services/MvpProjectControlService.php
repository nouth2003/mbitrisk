<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

namespace Mvp;

/**
 * Project Control service — Controls assigned to a Risk within a Project.
 *
 * Sources: LIBRARY (verified ce_control_library) and PROJECT_LOCAL.
 * All writes are confined to mvp_* tables. The shared ce_control_library is
 * read-only and never modified.
 */
class ProjectControlService
{
    public const SOURCE_LIBRARY = 'LIBRARY';
    public const SOURCE_PROJECT_LOCAL = 'PROJECT_LOCAL';

    /**
     * Search verified, active library controls (read-only).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function librarySearch(string $term = '', int $limit = 25): array
    {
        $db = db_open();
        $term = trim($term);
        $limit = max(1, min(100, $limit));
        if ($term === '') {
            $stmt = $db->prepare(
                "SELECT control_id, title, framework, description, control_type, domain
                 FROM ce_control_library
                 WHERE status = 'active'
                 ORDER BY control_id ASC
                 LIMIT " . $limit
            );
            $stmt->execute();
        } else {
            $like = '%' . $term . '%';
            $stmt = $db->prepare(
                "SELECT control_id, title, framework, description, control_type, domain
                 FROM ce_control_library
                 WHERE status = 'active'
                   AND (control_id LIKE :like OR title LIKE :like)
                 ORDER BY control_id ASC
                 LIMIT " . $limit
            );
            $stmt->bindValue(':like', $like, \PDO::PARAM_STR);
            $stmt->execute();
        }
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        db_close($db);
        return $rows;
    }

    /**
     * Verify a team exists (shared team master is read-only here).
     */
    public static function teamExists(int $teamId): bool
    {
        if ($teamId <= 0) {
            return false;
        }
        $db = db_open();
        $stmt = $db->prepare('SELECT COUNT(*) FROM team WHERE value = :id');
        $stmt->bindValue(':id', $teamId, \PDO::PARAM_INT);
        $stmt->execute();
        $n = (int) $stmt->fetchColumn();
        db_close($db);
        return $n > 0;
    }

    /**
     * Load a control row after verifying project scope and risk↔project link.
     *
     * @return array{ok:bool, control:?array, error:?string}
     */
    public static function resolve(int $uid, int $projectId, int $riskId, int $controlId): array
    {
        $project = ProjectAccessService::resolve($uid, $projectId);
        if (!$project['ok']) {
            return ['ok' => false, 'control' => null, 'error' => $project['error']];
        }
        if (ProjectRiskService::get($uid, $projectId, $riskId) === null) {
            return ['ok' => false, 'control' => null, 'error' => 'Risk is not validly linked to the project'];
        }
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT * FROM mvp_project_risk_controls
             WHERE id = :id AND project_id = :pid AND risk_id = :rid'
        );
        $stmt->bindValue(':id', $controlId, \PDO::PARAM_INT);
        $stmt->bindValue(':pid', $projectId, \PDO::PARAM_INT);
        $stmt->bindValue(':rid', $riskId, \PDO::PARAM_INT);
        $stmt->execute();
        $control = $stmt->fetch(\PDO::FETCH_ASSOC);
        db_close($db);
        if (empty($control)) {
            return ['ok' => false, 'control' => null, 'error' => 'Control not found for this project/risk'];
        }
        return ['ok' => true, 'control' => $control, 'error' => null];
    }

    /**
     * List controls for a risk, each with teams and measure counts.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listForRisk(int $uid, int $projectId, int $riskId): array
    {
        $project = ProjectAccessService::resolve($uid, $projectId);
        if (!$project['ok']) {
            return [];
        }
        if (ProjectRiskService::get($uid, $projectId, $riskId) === null) {
            return [];
        }
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT c.*,
                    (SELECT COUNT(*) FROM mvp_project_control_measures m WHERE m.project_risk_control_id = c.id) AS measure_count
             FROM mvp_project_risk_controls c
             WHERE c.project_id = :pid AND c.risk_id = :rid
             ORDER BY c.id ASC'
        );
        $stmt->bindValue(':pid', $projectId, \PDO::PARAM_INT);
        $stmt->bindValue(':rid', $riskId, \PDO::PARAM_INT);
        $stmt->execute();
        $controls = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        foreach ($controls as &$c) {
            $c['teams'] = self::teams((int) $c['id']);
        }
        unset($c);
        return $controls;
    }

    /**
     * Teams (PRIMARY + SUPPORTING) for a control, with names.
     *
     * @return array{primary:?array, supporting:array<int,array>}
     */
    public static function teams(int $controlId): array
    {
        $db = \db_open();
        $stmt = $db->prepare(
            'SELECT ct.team_id, ct.assignment_type, t.name AS team_name, t.center_id, c.name AS center_name
             FROM mvp_project_control_teams ct
             LEFT JOIN team t ON t.value = ct.team_id
             LEFT JOIN centers c ON c.id = t.center_id
             WHERE ct.project_risk_control_id = :cid
             ORDER BY ct.assignment_type, ct.team_id'
        );
        $stmt->bindValue(':cid', $controlId, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        \db_close($db);

        $primary = null;
        $supporting = [];
        foreach ($rows as $r) {
            $entry = [
                'team_id' => (int) $r['team_id'],
                'team_name' => (string) ($r['team_name'] ?? ''),
                'center_id' => isset($r['center_id']) ? (int) $r['center_id'] : null,
                'center_name' => (string) ($r['center_name'] ?? ''),
            ];
            if ($r['assignment_type'] === 'PRIMARY') {
                $primary = $entry;
            } else {
                $supporting[] = $entry;
            }
        }
        return ['primary' => $primary, 'supporting' => $supporting];
    }

    /**
     * Batched project-level control/measure counts and distinct primary teams
     * for the landing page.
     *
     * @param array<int, int> $projectIds
     * @return array<int, array{controls:int, measures:int, primary_teams:array<int, string>}>
     */
    public static function projectSummaries(array $projectIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $projectIds), static function ($id) {
            return $id > 0;
        }));
        if (empty($ids)) {
            return [];
        }
        $in = implode(',', $ids);
        $db = \db_open();
        $counts = $db->query(
            "SELECT c.project_id,
                    COUNT(DISTINCT c.id) AS controls,
                    COUNT(DISTINCT m.id) AS measures
             FROM mvp_project_risk_controls c
             LEFT JOIN mvp_project_control_measures m ON m.project_risk_control_id = c.id
             WHERE c.project_id IN ({$in})
             GROUP BY c.project_id"
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        $teamRows = $db->query(
            "SELECT DISTINCT c.project_id, t.name AS team_name
             FROM mvp_project_risk_controls c
             JOIN mvp_project_control_teams ct ON ct.project_risk_control_id = c.id AND ct.assignment_type = 'PRIMARY'
             LEFT JOIN team t ON t.value = ct.team_id
             WHERE c.project_id IN ({$in})
             ORDER BY t.name ASC"
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        \db_close($db);

        $out = [];
        foreach ($counts as $row) {
            $out[(int) $row['project_id']] = [
                'controls' => (int) $row['controls'],
                'measures' => (int) $row['measures'],
                'primary_teams' => [],
            ];
        }
        foreach ($teamRows as $tr) {
            $pid = (int) $tr['project_id'];
            if (!isset($out[$pid])) {
                $out[$pid] = ['controls' => 0, 'measures' => 0, 'primary_teams' => []];
            }
            $name = trim((string) ($tr['team_name'] ?? ''));
            if ($name !== '') {
                $out[$pid]['primary_teams'][] = $name;
            }
        }
        return $out;
    }

    /**
     * Assign a verified library control to a risk in a project.
     *
     * @return array{ok:bool, control:?array, error:?string}
     */
    public static function assignLibrary(int $uid, int $projectId, int $riskId, string $libraryControlId): array
    {
        $project = ProjectAccessService::resolve($uid, $projectId);
        if (!$project['ok']) {
            return ['ok' => false, 'control' => null, 'error' => $project['error']];
        }
        if (ProjectRiskService::get($uid, $projectId, $riskId) === null) {
            return ['ok' => false, 'control' => null, 'error' => 'Risk is not validly linked to the project'];
        }

        // Verify the library control (active only).
        $db = db_open();
        $stmt = $db->prepare(
            "SELECT control_id, title, framework, description, control_type, domain
             FROM ce_control_library WHERE control_id = :cid AND status = 'active'"
        );
        $stmt->bindValue(':cid', $libraryControlId, \PDO::PARAM_STR);
        $stmt->execute();
        $lib = $stmt->fetch(\PDO::FETCH_ASSOC);
        db_close($db);
        if (empty($lib)) {
            return ['ok' => false, 'control' => null, 'error' => 'Library control not found or not active'];
        }

        $snapshot = [
            'control_id' => $lib['control_id'],
            'title' => $lib['title'],
            'framework' => $lib['framework'],
            'control_type' => $lib['control_type'] ?? null,
            'domain' => $lib['domain'] ?? null,
        ];

        return self::insert(
            $uid, $projectId, $riskId,
            self::SOURCE_LIBRARY,
            (string) $lib['control_id'],
            (string) $lib['control_id'],
            (string) $lib['title'],
            isset($lib['description']) ? (string) $lib['description'] : null,
            isset($lib['framework']) ? (string) $lib['framework'] : null,
            $snapshot
        );
    }

    /**
     * Create a project-local control.
     *
     * @return array{ok:bool, control:?array, error:?string}
     */
    public static function createLocal(int $uid, int $projectId, int $riskId, array $data): array
    {
        $project = ProjectAccessService::resolve($uid, $projectId);
        if (!$project['ok']) {
            return ['ok' => false, 'control' => null, 'error' => $project['error']];
        }
        if (ProjectRiskService::get($uid, $projectId, $riskId) === null) {
            return ['ok' => false, 'control' => null, 'error' => 'Risk is not validly linked to the project'];
        }
        $code = trim((string) ($data['control_code'] ?? ''));
        $name = trim((string) ($data['control_name'] ?? ''));
        if ($code === '' || $name === '') {
            return ['ok' => false, 'control' => null, 'error' => 'Control code and name are required'];
        }
        $framework = trim((string) ($data['framework'] ?? ''));
        $description = trim((string) ($data['control_description'] ?? ''));

        return self::insert(
            $uid, $projectId, $riskId,
            self::SOURCE_PROJECT_LOCAL,
            null, $code, $name,
            $description === '' ? null : $description,
            $framework === '' ? null : $framework,
            null
        );
    }

    /**
     * Update a project-local control (library controls are read-only).
     *
     * @return array{ok:bool, control:?array, error:?string}
     */
    public static function updateLocal(int $uid, int $projectId, int $riskId, int $controlId, array $data): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId);
        if (!$res['ok']) {
            return ['ok' => false, 'control' => null, 'error' => $res['error']];
        }
        $control = $res['control'];
        if ($control['control_source'] !== self::SOURCE_PROJECT_LOCAL) {
            return ['ok' => false, 'control' => null, 'error' => 'Library control information is read-only'];
        }
        $name = trim((string) ($data['control_name'] ?? $control['control_name']));
        $framework = trim((string) ($data['framework'] ?? ''));
        $description = trim((string) ($data['control_description'] ?? ''));
        if ($name === '') {
            return ['ok' => false, 'control' => null, 'error' => 'Control name is required'];
        }

        $db = db_open();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'UPDATE mvp_project_risk_controls
                 SET control_name = :name,
                     framework = :fw,
                     control_description = :desc,
                     updated_by = :uid
                 WHERE id = :id'
            );
            $stmt->bindValue(':name', $name, \PDO::PARAM_STR);
            $stmt->bindValue(':fw', $framework === '' ? null : $framework, \PDO::PARAM_STR);
            $stmt->bindValue(':desc', $description === '' ? null : $description, \PDO::PARAM_STR);
            $stmt->bindValue(':uid', $uid, \PDO::PARAM_INT);
            $stmt->bindValue(':id', $controlId, \PDO::PARAM_INT);
            $stmt->execute();
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            db_close($db);
            return ['ok' => false, 'control' => null, 'error' => 'Update failed'];
        }
        db_close($db);

        ProjectControlAuditService::record(
            $uid, $projectId, $riskId, 'control', $controlId, 'control.updated',
            [
                'control_name' => $control['control_name'],
                'framework' => $control['framework'],
                'control_description' => $control['control_description'],
            ],
            [
                'control_name' => $name,
                'framework' => $framework === '' ? null : $framework,
                'control_description' => $description === '' ? null : $description,
            ]
        );
        $updated = self::resolve($uid, $projectId, $riskId, $controlId);
        return ['ok' => true, 'control' => $updated['control'], 'error' => null];
    }

    /**
     * Delete a control assignment from a risk in a project (cascade deletes its
     * team assignments and measures inside MVP tables only).
     *
     * @return array{ok:bool, error:?string}
     */
    public static function delete(int $uid, int $projectId, int $riskId, int $controlId): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error']];
        }
        $control = $res['control'];
        $db = \db_open();
        $stmt = $db->prepare('DELETE FROM mvp_project_risk_controls WHERE id = :id');
        $stmt->bindValue(':id', $controlId, \PDO::PARAM_INT);
        $stmt->execute();
        \db_close($db);

        ProjectControlAuditService::record(
            $uid, $projectId, $riskId, 'control', $controlId, 'control.deleted',
            ['control_code' => $control['control_code'], 'control_source' => $control['control_source']],
            null
        );
        return ['ok' => true, 'error' => null];
    }

    /**
     * Set (or change) the PRIMARY team of a control. Cascades to INHERITED
     * measures only. Overridden measures and supporting teams are untouched.
     *
     * @return array{ok:bool, error:?string}
     */
    public static function setPrimaryTeam(int $uid, int $projectId, int $riskId, int $controlId, int $teamId): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error']];
        }
        if (!self::teamExists($teamId)) {
            return ['ok' => false, 'error' => 'Invalid team'];
        }
        $before = self::teams($controlId);
        $actionName = $before['primary'] === null ? 'control.primary_team.assigned' : 'control.primary_team.changed';
        $cascadedMeasures = [];

        $db = \db_open();
        $db->beginTransaction();
        try {
            // Remove any existing assignment for this team (prevents PRIMARY+SUPPORTING overlap).
            $s = $db->prepare('DELETE FROM mvp_project_control_teams WHERE project_risk_control_id = :cid AND team_id = :tid');
            $s->bindValue(':cid', $controlId, \PDO::PARAM_INT);
            $s->bindValue(':tid', $teamId, \PDO::PARAM_INT);
            $s->execute();

            // Remove the old PRIMARY (exactly one primary invariant).
            $s = $db->prepare("DELETE FROM mvp_project_control_teams WHERE project_risk_control_id = :cid AND assignment_type = 'PRIMARY'");
            $s->bindValue(':cid', $controlId, \PDO::PARAM_INT);
            $s->execute();

            $s = $db->prepare("INSERT INTO mvp_project_control_teams (project_risk_control_id, team_id, assignment_type, created_by) VALUES (:cid, :tid, 'PRIMARY', :uid)");
            $s->bindValue(':cid', $controlId, \PDO::PARAM_INT);
            $s->bindValue(':tid', $teamId, \PDO::PARAM_INT);
            $s->bindValue(':uid', $uid, \PDO::PARAM_INT);
            $s->execute();

            // Fetch all INHERITED measures and their current primary team before cascade.
            $s = $db->prepare(
                "SELECT m.id AS measure_id, mt.team_id AS prev_team_id
                 FROM mvp_project_control_measures m
                 LEFT JOIN mvp_project_measure_teams mt
                   ON mt.project_control_measure_id = m.id AND mt.assignment_type = 'PRIMARY'
                 WHERE m.project_risk_control_id = :cid
                   AND m.primary_team_mode = 'INHERITED'"
            );
            $s->bindValue(':cid', $controlId, \PDO::PARAM_INT);
            $s->execute();
            $inheritedRows = $s->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            $delOverlap = $db->prepare('DELETE FROM mvp_project_measure_teams WHERE project_control_measure_id = :mid AND team_id = :tid');
            $delPrimary = $db->prepare("DELETE FROM mvp_project_measure_teams WHERE project_control_measure_id = :mid AND assignment_type = 'PRIMARY'");
            $insPrimary = $db->prepare("INSERT INTO mvp_project_measure_teams (project_control_measure_id, team_id, assignment_type, created_by) VALUES (:mid, :tid, 'PRIMARY', :uid)");

            foreach ($inheritedRows as $row) {
                $mid = (int) $row['measure_id'];
                $prevTid = $row['prev_team_id'] !== null ? (int) $row['prev_team_id'] : null;

                // Ensure no PRIMARY/SUPPORTING overlap if the new primary was previously supporting.
                $delOverlap->bindValue(':mid', $mid, \PDO::PARAM_INT);
                $delOverlap->bindValue(':tid', $teamId, \PDO::PARAM_INT);
                $delOverlap->execute();

                $delPrimary->bindValue(':mid', $mid, \PDO::PARAM_INT);
                $delPrimary->execute();

                $insPrimary->bindValue(':mid', $mid, \PDO::PARAM_INT);
                $insPrimary->bindValue(':tid', $teamId, \PDO::PARAM_INT);
                $insPrimary->bindValue(':uid', $uid, \PDO::PARAM_INT);
                $insPrimary->execute();

                if ($prevTid !== $teamId) {
                    $cascadedMeasures[] = ['measure_id' => $mid, 'before_team_id' => $prevTid, 'after_team_id' => $teamId];
                }
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            \db_close($db);
            return ['ok' => false, 'error' => 'Failed to set primary team'];
        }
        \db_close($db);

        ProjectControlAuditService::record(
            $uid, $projectId, $riskId, 'control', $controlId, $actionName,
            $before, self::teams($controlId)
        );
        foreach ($cascadedMeasures as $cm) {
            ProjectControlAuditService::record(
                $uid, $projectId, $riskId, 'measure', $cm['measure_id'], 'measure.primary_team.inherited_updated',
                ['primary_team_id' => $cm['before_team_id'], 'primary_team_mode' => 'INHERITED'],
                ['primary_team_id' => $cm['after_team_id'], 'primary_team_mode' => 'INHERITED']
            );
        }
        return ['ok' => true, 'error' => null];
    }

    /**
     * Add a SUPPORTING team to a control.
     *
     * @return array{ok:bool, error:?string}
     */
    public static function addSupportingTeam(int $uid, int $projectId, int $riskId, int $controlId, int $teamId): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error']];
        }
        if (!self::teamExists($teamId)) {
            return ['ok' => false, 'error' => 'Invalid team'];
        }
        $teams = self::teams($controlId);
        if ($teams['primary'] !== null && (int) $teams['primary']['team_id'] === $teamId) {
            return ['ok' => false, 'error' => 'Team is already the primary team'];
        }
        foreach ($teams['supporting'] as $sp) {
            if ((int) $sp['team_id'] === $teamId) {
                return ['ok' => false, 'error' => 'Team is already a supporting team'];
            }
        }

        $db = db_open();
        try {
            $stmt = $db->prepare("INSERT INTO mvp_project_control_teams (project_risk_control_id, team_id, assignment_type, created_by) VALUES (:cid, :tid, 'SUPPORTING', :uid)");
            $stmt->bindValue(':cid', $controlId, \PDO::PARAM_INT);
            $stmt->bindValue(':tid', $teamId, \PDO::PARAM_INT);
            $stmt->bindValue(':uid', $uid, \PDO::PARAM_INT);
            $stmt->execute();
        } catch (\Throwable $e) {
            db_close($db);
            return ['ok' => false, 'error' => 'Failed to add supporting team'];
        }
        db_close($db);

        ProjectControlAuditService::record(
            $uid, $projectId, $riskId, 'control', $controlId, 'control.supporting_team.added',
            null, ['team_id' => $teamId]
        );
        return ['ok' => true, 'error' => null];
    }

    /**
     * Remove a SUPPORTING team from a control.
     *
     * @return array{ok:bool, error:?string}
     */
    public static function removeSupportingTeam(int $uid, int $projectId, int $riskId, int $controlId, int $teamId): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error']];
        }
        $db = db_open();
        $stmt = $db->prepare("DELETE FROM mvp_project_control_teams WHERE project_risk_control_id = :cid AND team_id = :tid AND assignment_type = 'SUPPORTING'");
        $stmt->bindValue(':cid', $controlId, \PDO::PARAM_INT);
        $stmt->bindValue(':tid', $teamId, \PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);

        ProjectControlAuditService::record(
            $uid, $projectId, $riskId, 'control', $controlId, 'control.supporting_team.removed',
            ['team_id' => $teamId], null
        );
        return ['ok' => true, 'error' => null];
    }

    /**
     * Shared insert with duplicate handling.
     *
     * @return array{ok:bool, control:?array, error:?string}
     */
    private static function insert(
        int $uid, int $projectId, int $riskId,
        string $source, ?string $libraryControlId, string $controlCode,
        string $controlName, ?string $description, ?string $framework, ?array $snapshot
    ): array {
        $db = db_open();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'INSERT INTO mvp_project_risk_controls
                    (project_id, risk_id, control_source, library_control_id, control_code,
                     control_name, control_description, framework, snapshot_json, created_by)
                 VALUES (:pid, :rid, :src, :lcid, :code, :name, :desc, :fw, :snap, :uid)'
            );
            $stmt->bindValue(':pid', $projectId, \PDO::PARAM_INT);
            $stmt->bindValue(':rid', $riskId, \PDO::PARAM_INT);
            $stmt->bindValue(':src', $source, \PDO::PARAM_STR);
            $stmt->bindValue(':lcid', $libraryControlId, \PDO::PARAM_STR);
            $stmt->bindValue(':code', $controlCode, \PDO::PARAM_STR);
            $stmt->bindValue(':name', $controlName, \PDO::PARAM_STR);
            $stmt->bindValue(':desc', $description, \PDO::PARAM_STR);
            $stmt->bindValue(':fw', $framework, \PDO::PARAM_STR);
            $stmt->bindValue(':snap', $snapshot === null ? null : json_encode($snapshot, JSON_UNESCAPED_UNICODE), \PDO::PARAM_STR);
            $stmt->bindValue(':uid', $uid, \PDO::PARAM_INT);
            $stmt->execute();
            $id = (int) $db->lastInsertId();
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            db_close($db);
            // Most likely a duplicate (project_id, risk_id, control_code).
            return ['ok' => false, 'control' => null, 'error' => 'Control already assigned to this risk'];
        }
        db_close($db);

        ProjectControlAuditService::record(
            $uid, $projectId, $riskId, 'control', $id, 'control.created',
            null, ['control_code' => $controlCode, 'control_source' => $source]
        );
        $res = self::resolve($uid, $projectId, $riskId, $id);
        return ['ok' => true, 'control' => $res['control'], 'error' => null];
    }
}
