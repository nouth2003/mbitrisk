-- Notification action tracking + reference linkage
-- Unread badge counts only: is_read = 0 AND is_actioned = 0
-- Prefer running via notifications_ensure_schema() (idempotent). This file is for ops/manual apply.

ALTER TABLE `user_notifications`
    ADD COLUMN `is_actioned` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_read`;

ALTER TABLE `user_notifications`
    ADD COLUMN `reference_type` VARCHAR(64) NULL DEFAULT NULL AFTER `priority`;

ALTER TABLE `user_notifications`
    ADD COLUMN `reference_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `reference_type`;

ALTER TABLE `user_notifications`
    ADD INDEX `idx_user_unread_actioned` (`user_id`, `is_read`, `is_actioned`, `created_at`);

ALTER TABLE `user_notifications`
    ADD INDEX `idx_user_reference` (`user_id`, `reference_type`, `reference_id`);
