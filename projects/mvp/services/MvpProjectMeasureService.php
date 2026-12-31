<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

namespace Mvp;

/**
 * Project Measure service — Measures under a Project Control.
 *
 * Primary-team inheritance (option C):
 *   - INHERITED  : measure follows the parent Control's primary team.
 *   - OVERRIDDEN : measure primary team is explicitly set and independent.
 * A PRIMARY row is always materialized in mvp_project_measure_teams so the
 * "exactly one primary team" invariant is explicit; the mode flag determines
 * whether that row follows the parent on cascade.
 */
class ProjectMeasureService
{
    public const MODE_INHERITED = 'INHERITED';
    public const MODE_OVERRIDDEN = 'OVERRIDDEN';

    /**
     * Resolve a measure within its project/risk/control scope.
     *
     * @return array{ok:bool, measure:?array, error:?string}
     */
    public static function resolve(int $uid, int $projectId, int $riskId, int $controlId, int $measureId): array
    {
        $control = ProjectControlService::resolve($uid, $projectId, $riskId, $controlId);
        if (!$control['ok']) {
            return ['ok' => false, 'measure' => null, 'error' => $control['error']];
        }
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT * FROM mvp_project_control_measures
             WHERE id = :id AND project_risk_control_id = :cid'
        );
        $stmt->bindValue(':id', $measureId, \PDO::PARAM_INT);
        $stmt->bindValue(':cid', $controlId, \PDO::PARAM_INT);
        $stmt->execute();
        $measure = $stmt->fetch(\PDO::FETCH_ASSOC);
        db_close($db);
        if (empty($measure)) {
            return ['ok' => false, 'measure' => null, 'error' => 'Measure not found'];
        }
        return ['ok' => true, 'measure' => $measure, 'error' => null];
    }

    /**
     * Teams (PRIMARY + SUPPORTING) for a measure.
     *
     * @return array{primary:?array, supporting:array<int,array>}
     */
    public static function teams(int $measureId): array
    {
        $db = \db_open();
        $stmt = $db->prepare(
            'SELECT mt.team_id, mt.assignment_type, t.name AS team_name, t.center_id, c.name AS center_name
             FROM mvp_project_measure_teams mt
             LEFT JOIN team t ON t.value = mt.team_id
             LEFT JOIN centers c ON c.id = t.center_id
             WHERE mt.project_control_measure_id = :mid
             ORDER BY mt.assignment_type, mt.team_id'
        );
        $stmt->bindValue(':mid', $measureId, \PDO::PARAM_INT);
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
     * List measures for a control (each enriched with teams).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function list(int $uid, int $projectId, int $riskId, int $controlId): array
    {
        $control = ProjectControlService::resolve($uid, $projectId, $riskId, $controlId);
        if (!$control['ok']) {
            return [];
        }
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT * FROM mvp_project_control_measures
             WHERE project_risk_control_id = :cid
             ORDER BY sort_order ASC, id ASC'
        );
        $stmt->bindValue(':cid', $controlId, \PDO::PARAM_INT);
        $stmt->execute();
        $measures = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        foreach ($measures as &$m) {
            $m['teams'] = self::teams((int) $m['id']);
        }
        unset($m);
        return $measures;
    }

    /**
     * Create a measure. Primary team is inherited from the parent Control by
     * default (primary_team_mode = INHERITED).
     *
     * @return array{ok:bool, measure:?array, error:?string}
     */
    public static function create(int $uid, int $projectId, int $riskId, int $controlId, array $data): array
    {
        $control = ProjectControlService::resolve($uid, $projectId, $riskId, $controlId);
        if (!$control['ok']) {
            return ['ok' => false, 'measure' => null, 'error' => $control['error']];
        }
        $name = trim((string) ($data['measure_name'] ?? ''));
        if ($name === '') {
            return ['ok' => false, 'measure' => null, 'error' => 'Measure name is required'];
        }
        $description = trim((string) ($data['measure_description'] ?? ''));
        $status = trim((string) ($data['status'] ?? 'draft'));
        $sortOrder = (int) ($data['sort_order'] ?? 0);

        // Parent control primary team (default inheritance source).
        $controlTeams = ProjectControlService::teams($controlId);
        $primaryTeamId = $controlTeams['primary'] !== null ? (int) $controlTeams['primary']['team_id'] : 0;

        $db = db_open();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'INSERT INTO mvp_project_control_measures
                    (project_risk_control_id, measure_name, measure_description, primary_team_mode, status, sort_order, created_by)
                 VALUES (:cid, :name, :desc, :mode, :status, :sort, :uid)'
            );
            $stmt->bindValue(':cid', $controlId, \PDO::PARAM_INT);
            $stmt->bindValue(':name', $name, \PDO::PARAM_STR);
            $stmt->bindValue(':desc', $description === '' ? null : $description, \PDO::PARAM_STR);
            $stmt->bindValue(':mode', self::MODE_INHERITED, \PDO::PARAM_STR);
            $stmt->bindValue(':status', $status, \PDO::PARAM_STR);
            $stmt->bindValue(':sort', $sortOrder, \PDO::PARAM_INT);
            $stmt->bindValue(':uid', $uid, \PDO::PARAM_INT);
            $stmt->execute();
            $measureId = (int) $db->lastInsertId();

            if ($primaryTeamId > 0) {
                $s = $db->prepare("INSERT INTO mvp_project_measure_teams (project_control_measure_id, team_id, assignment_type, created_by) VALUES (:mid, :tid, 'PRIMARY', :uid)");
                $s->bindValue(':mid', $measureId, \PDO::PARAM_INT);
                $s->bindValue(':tid', $primaryTeamId, \PDO::PARAM_INT);
                $s->bindValue(':uid', $uid, \PDO::PARAM_INT);
                $s->execute();
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            db_close($db);
            return ['ok' => false, 'measure' => null, 'error' => 'Failed to create measure'];
        }
        db_close($db);

        ProjectControlAuditService::record(
            $uid, $projectId, $riskId, 'measure', $measureId, 'measure.created',
            null, ['measure_name' => $name, 'primary_team_mode' => self::MODE_INHERITED, 'primary_team_id' => $primaryTeamId]
        );
        $res = self::resolve($uid, $projectId, $riskId, $controlId, $measureId);
        return ['ok' => true, 'measure' => $res['measure'], 'error' => null];
    }

    /**
     * Update measure name/description/status/sort.
     *
     * @return array{ok:bool, measure:?array, error:?string}
     */
    public static function update(int $uid, int $projectId, int $riskId, int $controlId, int $measureId, array $data): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId, $measureId);
        if (!$res['ok']) {
            return ['ok' => false, 'measure' => null, 'error' => $res['error']];
        }
        $m = $res['measure'];
        $name = trim((string) ($data['measure_name'] ?? $m['measure_name']));
        if ($name === '') {
            return ['ok' => false, 'measure' => null, 'error' => 'Measure name is required'];
        }
        $description = trim((string) ($data['measure_description'] ?? ''));
        $allowedStatuses = ['draft', 'in_progress', 'implemented', 'validated', 'blocked', 'closed'];
        $rawStatus = trim((string) ($data['status'] ?? $m['status']));
        $status = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : (string) $m['status'];
        $sortOrder = (int) ($data['sort_order'] ?? $m['sort_order']);

        $db = \db_open();
        $stmt = $db->prepare(
            'UPDATE mvp_project_control_measures
             SET measure_name = :name, measure_description = :desc, status = :status, sort_order = :sort, updated_by = :uid
             WHERE id = :id'
        );
        $stmt->bindValue(':name', $name, \PDO::PARAM_STR);
        $stmt->bindValue(':desc', $description === '' ? null : $description, \PDO::PARAM_STR);
        $stmt->bindValue(':status', $status, \PDO::PARAM_STR);
        $stmt->bindValue(':sort', $sortOrder, \PDO::PARAM_INT);
        $stmt->bindValue(':uid', $uid, \PDO::PARAM_INT);
        $stmt->bindValue(':id', $measureId, \PDO::PARAM_INT);
        $stmt->execute();
        \db_close($db);

        ProjectControlAuditService::record(
            $uid, $projectId, $riskId, 'measure', $measureId, 'measure.updated',
            ['measure_name' => $m['measure_name'], 'status' => $m['status'], 'measure_description' => $m['measure_description']],
            ['measure_name' => $name, 'status' => $status, 'measure_description' => $description === '' ? null : $description]
        );
        $updated = self::resolve($uid, $projectId, $riskId, $controlId, $measureId);
        return ['ok' => true, 'measure' => $updated['measure'], 'error' => null];
    }

    /**
     * Delete a measure (and its team assignments via FK cascade).
     *
     * @return array{ok:bool, error:?string}
     */
    public static function delete(int $uid, int $projectId, int $riskId, int $controlId, int $measureId): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId, $measureId);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error']];
        }
        $m = $res['measure'];
        $db = \db_open();
        $stmt = $db->prepare('DELETE FROM mvp_project_control_measures WHERE id = :id');
        $stmt->bindValue(':id', $measureId, \PDO::PARAM_INT);
        $stmt->execute();
        \db_close($db);
        ProjectControlAuditService::record(
            $uid, $projectId, $riskId, 'measure', $measureId, 'measure.deleted',
            ['measure_name' => $m['measure_name'], 'status' => $m['status'], 'primary_team_mode' => $m['primary_team_mode']],
            null
        );
        return ['ok' => true, 'error' => null];
    }

    /**
     * Override the measure primary team (independent of the parent Control).
     *
     * @return array{ok:bool, error:?string}
     */
    public static function overridePrimary(int $uid, int $projectId, int $riskId, int $controlId, int $measureId, int $teamId): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId, $measureId);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error']];
        }
        if (!ProjectControlService::teamExists($teamId)) {
            return ['ok' => false, 'error' => 'Invalid team'];
        }
        $before = self::teams($measureId);

        $db = db_open();
        $db->beginTransaction();
        try {
            $s = $db->prepare('DELETE FROM mvp_project_measure_teams WHERE project_control_measure_id = :mid AND team_id = :tid');
            $s->bindValue(':mid', $measureId, \PDO::PARAM_INT);
            $s->bindValue(':tid', $teamId, \PDO::PARAM_INT);
            $s->execute();

            $s = $db->prepare("DELETE FROM mvp_project_measure_teams WHERE project_control_measure_id = :mid AND assignment_type = 'PRIMARY'");
            $s->bindValue(':mid', $measureId, \PDO::PARAM_INT);
            $s->execute();

            $s = $db->prepare("INSERT INTO mvp_project_measure_teams (project_control_measure_id, team_id, assignment_type, created_by) VALUES (:mid, :tid, 'PRIMARY', :uid)");
            $s->bindValue(':mid', $measureId, \PDO::PARAM_INT);
            $s->bindValue(':tid', $teamId, \PDO::PARAM_INT);
            $s->bindValue(':uid', $uid, \PDO::PARAM_INT);
            $s->execute();

            $s = $db->prepare("UPDATE mvp_project_control_measures SET primary_team_mode = 'OVERRIDDEN', updated_by = :uid WHERE id = :mid");
            $s->bindValue(':uid', $uid, \PDO::PARAM_INT);
            $s->bindValue(':mid', $measureId, \PDO::PARAM_INT);
            $s->execute();

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            db_close($db);
            return ['ok' => false, 'error' => 'Failed to override primary team'];
        }
        db_close($db);

        ProjectControlAuditService::record($uid, $projectId, $riskId, 'measure', $measureId, 'measure.primary_team.overridden', $before, self::teams($measureId));
        return ['ok' => true, 'error' => null];
    }

    /**
     * Restore inheritance: reset primary team to the parent Control's primary
     * team and set mode back to INHERITED.
     *
     * @return array{ok:bool, error:?string}
     */
    public static function restoreInheritance(int $uid, int $projectId, int $riskId, int $controlId, int $measureId): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId, $measureId);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error']];
        }
        $controlTeams = ProjectControlService::teams($controlId);
        $parentPrimary = $controlTeams['primary'] !== null ? (int) $controlTeams['primary']['team_id'] : 0;
        if ($parentPrimary <= 0) {
            return ['ok' => false, 'error' => 'Parent control has no primary team to inherit'];
        }
        $before = self::teams($measureId);

        $db = \db_open();
        $db->beginTransaction();
        try {
            // Remove any existing assignment for parentPrimary on this measure (prevents PRIMARY+SUPPORTING overlap).
            $s = $db->prepare('DELETE FROM mvp_project_measure_teams WHERE project_control_measure_id = :mid AND team_id = :tid');
            $s->bindValue(':mid', $measureId, \PDO::PARAM_INT);
            $s->bindValue(':tid', $parentPrimary, \PDO::PARAM_INT);
            $s->execute();

            $s = $db->prepare("DELETE FROM mvp_project_measure_teams WHERE project_control_measure_id = :mid AND assignment_type = 'PRIMARY'");
            $s->bindValue(':mid', $measureId, \PDO::PARAM_INT);
            $s->execute();

            $s = $db->prepare("INSERT INTO mvp_project_measure_teams (project_control_measure_id, team_id, assignment_type, created_by) VALUES (:mid, :tid, 'PRIMARY', :uid)");
            $s->bindValue(':mid', $measureId, \PDO::PARAM_INT);
            $s->bindValue(':tid', $parentPrimary, \PDO::PARAM_INT);
            $s->bindValue(':uid', $uid, \PDO::PARAM_INT);
            $s->execute();

            $s = $db->prepare("UPDATE mvp_project_control_measures SET primary_team_mode = 'INHERITED', updated_by = :uid WHERE id = :mid");
            $s->bindValue(':uid', $uid, \PDO::PARAM_INT);
            $s->bindValue(':mid', $measureId, \PDO::PARAM_INT);
            $s->execute();

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            db_close($db);
            return ['ok' => false, 'error' => 'Failed to restore inheritance'];
        }
        db_close($db);

        ProjectControlAuditService::record($uid, $projectId, $riskId, 'measure', $measureId, 'measure.inheritance.restored', $before, self::teams($measureId));
        return ['ok' => true, 'error' => null];
    }

    /**
     * Add a SUPPORTING team to a measure.
     *
     * @return array{ok:bool, error:?string}
     */
    public static function addSupportingTeam(int $uid, int $projectId, int $riskId, int $controlId, int $measureId, int $teamId): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId, $measureId);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error']];
        }
        if (!ProjectControlService::teamExists($teamId)) {
            return ['ok' => false, 'error' => 'Invalid team'];
        }
        $teams = self::teams($measureId);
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
            $stmt = $db->prepare("INSERT INTO mvp_project_measure_teams (project_control_measure_id, team_id, assignment_type, created_by) VALUES (:mid, :tid, 'SUPPORTING', :uid)");
            $stmt->bindValue(':mid', $measureId, \PDO::PARAM_INT);
            $stmt->bindValue(':tid', $teamId, \PDO::PARAM_INT);
            $stmt->bindValue(':uid', $uid, \PDO::PARAM_INT);
            $stmt->execute();
        } catch (\Throwable $e) {
            db_close($db);
            return ['ok' => false, 'error' => 'Failed to add supporting team'];
        }
        db_close($db);
        ProjectControlAuditService::record($uid, $projectId, $riskId, 'measure', $measureId, 'measure.supporting_team.added', null, ['team_id' => $teamId]);
        return ['ok' => true, 'error' => null];
    }

    /**
     * Remove a SUPPORTING team from a measure.
     *
     * @return array{ok:bool, error:?string}
     */
    public static function removeSupportingTeam(int $uid, int $projectId, int $riskId, int $controlId, int $measureId, int $teamId): array
    {
        $res = self::resolve($uid, $projectId, $riskId, $controlId, $measureId);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error']];
        }
        $db = db_open();
        $stmt = $db->prepare("DELETE FROM mvp_project_measure_teams WHERE project_control_measure_id = :mid AND team_id = :tid AND assignment_type = 'SUPPORTING'");
        $stmt->bindValue(':mid', $measureId, \PDO::PARAM_INT);
        $stmt->bindValue(':tid', $teamId, \PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
        ProjectControlAuditService::record($uid, $projectId, $riskId, 'measure', $measureId, 'measure.supporting_team.removed', ['team_id' => $teamId], null);
        return ['ok' => true, 'error' => null];
    }
}
