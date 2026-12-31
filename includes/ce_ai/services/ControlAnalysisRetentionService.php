<?php

class ControlAnalysisRetentionService
{
    public static function purgeOlderThan(int $days): int
    {
        if (!ce_ai_history_retention_enabled() || $days <= 0) {
            return 0;
        }

        if (!table_exists('control_ai_analysis_history')) {
            return 0;
        }

        ControlAnalysisHistoryService::ensureSchema();

        $db = db_open();
        $stmt = $db->prepare('
            DELETE FROM control_ai_analysis_history
            WHERE created_at < DATE_SUB(NOW(), INTERVAL :days DAY)
        ');
        $stmt->bindValue(':days', $days, PDO::PARAM_INT);
        $stmt->execute();
        $deleted = $stmt->rowCount();
        db_close($db);

        return (int) $deleted;
    }

    public static function countForControl(int $controlId): int
    {
        if ($controlId <= 0 || !table_exists('control_ai_analysis_history')) {
            return 0;
        }

        ControlAnalysisHistoryService::ensureSchema();

        $db = db_open();
        $stmt = $db->prepare('SELECT COUNT(*) FROM control_ai_analysis_history WHERE control_id = :control_id');
        $stmt->bindValue(':control_id', $controlId, PDO::PARAM_INT);
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();
        db_close($db);

        return $count;
    }

    public static function getRetentionDays(): int
    {
        $setting = get_setting('ai_control_history_retention_days', false, false);
        if ($setting === false || $setting === null || $setting === '') {
            return 365;
        }

        return max(1, (int) $setting);
    }
}
