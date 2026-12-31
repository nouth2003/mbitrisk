-- 115: RBAC Continuous Governance — audit runs, access reviews, exceptions
-- Does not modify authorization middleware or permissions catalog.

CREATE TABLE IF NOT EXISTS `rbac_audit_runs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `run_time` DATETIME NOT NULL,
    `status` VARCHAR(16) NOT NULL DEFAULT 'PASS',
    `critical_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `warning_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `report_file` VARCHAR(512) DEFAULT NULL,
    `executed_by` VARCHAR(128) NOT NULL DEFAULT 'system',
    `summary_json` TEXT DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_rbac_audit_runs_run_time` (`run_time`),
    KEY `idx_rbac_audit_runs_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `rbac_access_review_cycles` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `review_cycle` VARCHAR(64) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `reviewer_id` INT DEFAULT NULL,
    `status` VARCHAR(32) NOT NULL DEFAULT 'OPEN',
    `due_date` DATE DEFAULT NULL,
    `created_by` INT DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_at` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_rbac_review_cycle` (`review_cycle`),
    KEY `idx_rbac_review_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `rbac_access_reviews` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `review_cycle_id` INT UNSIGNED NOT NULL,
    `review_cycle` VARCHAR(64) NOT NULL,
    `user_id` INT NOT NULL,
    `current_roles` TEXT DEFAULT NULL,
    `current_scopes` TEXT DEFAULT NULL,
    `reviewer_id` INT DEFAULT NULL,
    `decision` VARCHAR(32) DEFAULT NULL,
    `comments` TEXT DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_at` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_rbac_access_reviews_cycle` (`review_cycle_id`),
    KEY `idx_rbac_access_reviews_user` (`user_id`),
    KEY `idx_rbac_access_reviews_decision` (`decision`),
    CONSTRAINT `fk_rbac_access_reviews_cycle`
        FOREIGN KEY (`review_cycle_id`) REFERENCES `rbac_access_review_cycles` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `rbac_exceptions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `exception_type` VARCHAR(64) NOT NULL,
    `reason` TEXT NOT NULL,
    `requested_by` INT DEFAULT NULL,
    `approved_by` INT DEFAULT NULL,
    `expires_at` DATETIME NOT NULL,
    `status` VARCHAR(32) NOT NULL DEFAULT 'REQUESTED',
    `metadata_json` TEXT DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rbac_exceptions_user` (`user_id`),
    KEY `idx_rbac_exceptions_status` (`status`),
    KEY `idx_rbac_exceptions_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SELECT '115 OK: RBAC continuous governance tables ready' AS status;
