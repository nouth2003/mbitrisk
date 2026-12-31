<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

namespace Mvp;

/**
 * Project↔Risk read service. Reuses project_risk_list()/project_risk_get(),
 * which INNER JOIN risks so only valid relationships are returned (dangling
 * rows are never surfaced and never repaired).
 */
class ProjectRiskService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function list(int $uid, int $projectId): array
    {
        $res = \project_risk_list($uid, $projectId, []);
        $risks = $res['risks'] ?? [];
        if (empty($risks)) {
            return [];
        }

        // Enrich with canonical risk_code via read-only batched query.
        $ids = array_values(array_unique(array_map(static function ($r) {
            return (int) ($r['risk_id'] ?? 0);
        }, $risks)));
        $ids = array_filter($ids, static function ($id) {
            return $id > 0;
        });

        $codes = [];
        if (!empty($ids)) {
            $in = implode(',', array_map('intval', $ids));
            $db = \db_open();
            $rows = $db->query("SELECT id, risk_code FROM risks WHERE id IN ({$in})")->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            \db_close($db);
            foreach ($rows as $row) {
                $codes[(int) $row['id']] = (string) ($row['risk_code'] ?? '');
            }
        }

        foreach ($risks as &$r) {
            $rid = (int) ($r['risk_id'] ?? 0);
            $code = trim((string) ($codes[$rid] ?? ''));
            $r['risk_code'] = $code !== '' ? $code : ('RISK-' . $rid);
        }
        unset($r);

        return $risks;
    }

    /**
     * @return array<string, mixed>|null  null when the risk is not validly
     *                                    linked to the project (or out of scope).
     */
    public static function get(int $uid, int $projectId, int $riskId): ?array
    {
        $risk = \project_risk_get($uid, $projectId, $riskId);
        if ($risk === null) {
            return null;
        }
        $db = \db_open();
        $stmt = $db->prepare('SELECT risk_code FROM risks WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $riskId, \PDO::PARAM_INT);
        $stmt->execute();
        $code = trim((string) ($stmt->fetchColumn() ?: ''));
        \db_close($db);
        $risk['risk_code'] = $code !== '' ? $code : ('RISK-' . $riskId);
        return $risk;
    }
}
