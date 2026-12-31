-- 119: AI System Classification module — schema extension, permissions, re-seed
-- Reuses the existing ai_classification_* / ai_* tables (legacy orphaned seed is cleaned
-- and replaced by the spec-aligned rule/question set). See scripts/apply_migration_119.php.
--
-- Deterministic rule-based classification ONLY. No scoring thresholds.
-- NOTE: CHECK constraint extensions (answer_type YES_NO, group_logic NONE) are applied by
-- scripts/apply_migration_119.php (idempotent drop-if-exists) before this file runs.

SET FOREIGN_KEY_CHECKS=0;

-- ---------------------------------------------------------------------------
-- 1. SCHEMA EXTENSION
-- ---------------------------------------------------------------------------

-- ai_systems: extensible metadata (STEP 1 wizard fields)
ALTER TABLE `ai_systems`
  ADD COLUMN IF NOT EXISTS `deployed_by` VARCHAR(255) NULL DEFAULT NULL AFTER `provider`,
  ADD COLUMN IF NOT EXISTS `business_function` VARCHAR(255) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `use_case` TEXT NULL,
  ADD COLUMN IF NOT EXISTS `environment` VARCHAR(64) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `owner_name` VARCHAR(255) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `contact` VARCHAR(255) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `business_process` TEXT NULL,
  ADD COLUMN IF NOT EXISTS `data_classification` VARCHAR(64) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `metadata` TEXT NULL COMMENT 'Extensible JSON metadata';

-- ai_classification_questions: spec Question Engine metadata
ALTER TABLE `ai_classification_questions`
  ADD COLUMN IF NOT EXISTS `category` VARCHAR(64) NULL DEFAULT NULL AFTER `question_code`,
  ADD COLUMN IF NOT EXISTS `description` TEXT NULL AFTER `question_text`,
  ADD COLUMN IF NOT EXISTS `evidence_required` TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS `version` VARCHAR(32) NULL DEFAULT NULL;

-- ai_classification_rules: explicit kind (TRIGGER / COMPOSITE)
ALTER TABLE `ai_classification_rules`
  ADD COLUMN IF NOT EXISTS `rule_kind` VARCHAR(16) NULL DEFAULT NULL AFTER `rule_type`;

-- ai_classification_assessments: matched rule + immutable rule version snapshot
ALTER TABLE `ai_classification_assessments`
  ADD COLUMN IF NOT EXISTS `matched_rule` VARCHAR(64) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `rule_version_label` VARCHAR(32) NULL DEFAULT NULL;

-- ai_classification_rule_conditions: support RULE sub-conditions (e.g. NOT HIGH via NEQ)
--   answer_code / expected_value became nullable: RULE-type conditions carry no answer code/value.
ALTER TABLE `ai_classification_rule_conditions`
  ADD COLUMN IF NOT EXISTS `condition_type` VARCHAR(16) NOT NULL DEFAULT 'ANSWER',
  ADD COLUMN IF NOT EXISTS `sub_rule_code` VARCHAR(64) NULL DEFAULT NULL,
  MODIFY COLUMN `answer_code` VARCHAR(64) NULL DEFAULT NULL,
  MODIFY COLUMN `expected_value` VARCHAR(16) NULL DEFAULT NULL;

-- ai_classification_answers: link back to the question definition
ALTER TABLE `ai_classification_answers`
  ADD COLUMN IF NOT EXISTS `question_id` INT(10) UNSIGNED NULL DEFAULT NULL;

-- Evidence table: an answer may carry many evidence rows
CREATE TABLE IF NOT EXISTS `ai_classification_evidence` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `answer_id` INT(10) UNSIGNED NOT NULL,
  `assessment_id` INT(10) UNSIGNED NOT NULL,
  `evidence_type` VARCHAR(32) NOT NULL DEFAULT 'comment' COMMENT 'comment|file|url|document',
  `comment_text` TEXT NULL,
  `url` TEXT NULL,
  `document_ref` VARCHAR(255) NULL DEFAULT NULL,
  `file_name` VARCHAR(255) NULL DEFAULT NULL,
  `file_unique_name` VARCHAR(64) NULL DEFAULT NULL,
  `file_type` VARCHAR(128) NULL DEFAULT NULL,
  `file_size` INT(11) NULL DEFAULT NULL,
  `file_content` LONGBLOB NULL,
  `uploaded_by` INT(11) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ai_evidence_answer` (`answer_id`),
  KEY `idx_ai_evidence_assessment` (`assessment_id`),
  CONSTRAINT `fk_ai_evidence_answer` FOREIGN KEY (`answer_id`) REFERENCES `ai_classification_answers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ai_evidence_assessment` FOREIGN KEY (`assessment_id`) REFERENCES `ai_classification_assessments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 2. PERMISSIONS (RBAC catalog is frozen at runtime; migration may mutate)
-- ---------------------------------------------------------------------------
INSERT INTO permissions (`key`, category, name, description, `order`)
SELECT v.`key`, v.category, v.name, v.description, v.`order`
FROM (
    SELECT 'ai_classification.view' AS `key`, 'AI_CLASSIFICATION' AS category,
           'AI Classification View' AS name,
           'View AI systems, assessments and classification history' AS description, 930 AS `order`
    UNION ALL SELECT 'ai_classification.create', 'AI_CLASSIFICATION',
           'AI Classification Create',
           'Create AI systems and assessments', 931
    UNION ALL SELECT 'ai_classification.edit', 'AI_CLASSIFICATION',
           'AI Classification Edit',
           'Edit AI systems and draft assessments', 932
    UNION ALL SELECT 'ai_classification.assess', 'AI_CLASSIFICATION',
           'AI Classification Assess',
           'Run classification assessments (deterministic rule engine)', 933
    UNION ALL SELECT 'ai_classification.admin', 'AI_CLASSIFICATION',
           'AI Classification Admin',
           'Manage classification questions, rules and versions', 934
) AS v
WHERE NOT EXISTS (SELECT 1 FROM permissions p WHERE p.`key` = v.`key`);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` IN (
    'ai_classification.view',
    'ai_classification.create',
    'ai_classification.edit',
    'ai_classification.assess'
)
WHERE UPPER(r.slug) IN ('GLOBAL_ADMIN', 'RISK_TEAM')
  AND NOT EXISTS (
      SELECT 1 FROM role_permissions rp
      WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` = 'ai_classification.admin'
WHERE UPPER(r.slug) = 'GLOBAL_ADMIN'
  AND NOT EXISTS (
      SELECT 1 FROM role_permissions rp
      WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );

-- ---------------------------------------------------------------------------
-- 3. CLEAN LEGACY ORPHANED SEED (no application code ever referenced this data)
-- ---------------------------------------------------------------------------
DELETE FROM ai_classification_rule_results;
DELETE FROM ai_classification_risk_links;
DELETE FROM ai_classification_answers;
DELETE FROM ai_classification_assessments;
DELETE FROM ai_classification_rule_conditions;
DELETE FROM ai_classification_condition_groups;
DELETE FROM ai_classification_questions;
DELETE FROM ai_classification_rules;
DELETE FROM ai_classification_rule_control_map;
DELETE FROM ai_classification_rule_set_versions;
DELETE FROM ai_classification_rule_sets;
DELETE FROM ai_regulation_versions;
DELETE FROM ai_regulations;
DELETE FROM ai_systems;

-- ---------------------------------------------------------------------------
-- 4. SEED — Regulation / Rule set / Version 1.0.0
-- ---------------------------------------------------------------------------
INSERT INTO ai_regulations (code, name, description, status)
VALUES ('VN_AI_REG', 'Vietnam AI Regulatory Classification Baseline',
        'Vietnam AI regulatory classification baseline for AI PL classification.', 'active');
SET @reg_id = LAST_INSERT_ID();

INSERT INTO ai_regulation_versions (regulation_id, version_label, effective_from, effective_to, status, notes)
VALUES (@reg_id, '2026.1', CURDATE(), NULL, 'active', 'Initial baseline.');
SET @reg_ver_id = LAST_INSERT_ID();

INSERT INTO ai_classification_rule_sets (code, name, regulation_id, status)
VALUES ('VN_AI_PL_CLASSIFIER', 'Vietnam AI PL Classification Rules', @reg_id, 'active');
SET @rs_id = LAST_INSERT_ID();

INSERT INTO ai_classification_rule_set_versions (rule_set_id, version_label, effective_from, effective_to, status, created_by)
VALUES (@rs_id, '1.0.0', CURDATE(), NULL, 'active', 0);
SET @rsv = LAST_INSERT_ID();

-- ---------------------------------------------------------------------------
-- 5. SEED — Rules (deterministic, no scoring)
-- ---------------------------------------------------------------------------
INSERT INTO ai_classification_rules (rule_set_version_id, rule_code, rule_name, risk_level, rule_type, rule_kind, description, priority, version, status)
VALUES (@rsv, 'HIGH_BANKING_TRANSACTION', 'Automated High-Value Banking Transaction', 'HIGH', 'HIGH', 'TRIGGER',
        'AI autonomously creates/modifies/confirms/approves high-value banking transactions without human pre-control.', 10, '1.0.0', 'active');
SET @r_bank = LAST_INSERT_ID();

INSERT INTO ai_classification_rules (rule_set_version_id, rule_code, rule_name, risk_level, rule_type, rule_kind, description, priority, version, status)
VALUES (@rsv, 'HIGH_CREDIT_DECISION', 'Automated Credit Decision', 'HIGH', 'HIGH', 'TRIGGER',
        'AI makes the final credit approval/rejection decision used directly for lending/disbursement without independent credit officer approval.', 20, '1.0.0', 'active');
SET @r_credit = LAST_INSERT_ID();

INSERT INTO ai_classification_rules (rule_set_version_id, rule_code, rule_name, risk_level, rule_type, rule_kind, description, priority, version, status)
VALUES (@rsv, 'HIGH', 'High Risk Composite', 'HIGH', 'HIGH', 'COMPOSITE',
        'ANY of the HIGH trigger rules (HIGH_BANKING_TRANSACTION, HIGH_CREDIT_DECISION).', 5, '1.0.0', 'active');
SET @r_high = LAST_INSERT_ID();

INSERT INTO ai_classification_rules (rule_set_version_id, rule_code, rule_name, risk_level, rule_type, rule_kind, description, priority, version, status)
VALUES (@rsv, 'MEDIUM', 'Misleading / Manipulative AI Interaction', 'MEDIUM', 'MEDIUM_TRIGGER', 'TRIGGER',
        'Not HIGH AND users may not recognize AI interaction/content AND no MEDIUM exclusion applies.', 100, '1.0.0', 'active');
SET @r_medium = LAST_INSERT_ID();

-- ---------------------------------------------------------------------------
-- 6. SEED — Questions (exactly 12, per spec HIGH-01/02, MEDIUM-01, MEDIUM-EX-01..05)
-- ---------------------------------------------------------------------------
INSERT INTO ai_classification_questions
    (rule_set_version_id, question_code, prompt_key, wizard_step, sort_order, answer_type, status,
     question_text, description, category, evidence_required, version, allow_na, allow_unknown)
VALUES
(@rsv, 'HIGH-BANK-01', 'ai_q_high_bank_01', 2, 10, 'YES_NO', 'active',
 'Hệ thống có khả năng tự tạo, sửa đổi, xác nhận và phê duyệt giao dịch không?',
 'AI can autonomously create, modify, confirm and approve transactions.', 'HIGH_BANKING', 1, '1.0.0', 0, 0),
(@rsv, 'HIGH-BANK-02', 'ai_q_high_bank_02', 2, 20, 'YES_NO', 'active',
 'Giao dịch có mức giá trị cao theo quy định của Ngân hàng Nhà nước không?',
 'Transaction value meets the high-value threshold set by the State Bank of Vietnam.', 'HIGH_BANKING', 1, '1.0.0', 0, 0),
(@rsv, 'HIGH-BANK-03', 'ai_q_high_bank_03', 2, 30, 'YES_NO', 'active',
 'Không có sự kiểm tra, phê duyệt hoặc kiểm soát của con người trước khi giao dịch được thực hiện không?',
 'No human check, approval or control occurs before the transaction is executed.', 'HIGH_BANKING', 1, '1.0.0', 0, 0),
(@rsv, 'HIGH-CREDIT-01', 'ai_q_high_credit_01', 3, 10, 'YES_NO', 'active',
 'Hệ thống đưa ra quyết định cuối cùng về việc phê duyệt hoặc từ chối cấp tín dụng?',
 'The system makes the final decision to approve or reject credit.', 'HIGH_CREDIT', 1, '1.0.0', 0, 0),
(@rsv, 'HIGH-CREDIT-02', 'ai_q_high_credit_02', 3, 20, 'YES_NO', 'active',
 'Quyết định của hệ thống được sử dụng trực tiếp để cấp tín dụng hoặc giải ngân mà không có sự phê duyệt độc lập của cán bộ tín dụng?',
 'Decision is used directly for lending/disbursement without independent credit officer approval.', 'HIGH_CREDIT', 1, '1.0.0', 0, 0),
(@rsv, 'HIGH-CREDIT-03', 'ai_q_high_credit_03', 3, 30, 'YES_NO', 'active',
 'Khoản vay có mức giá trị theo quy định của Ngân hàng Nhà nước?',
 'Loan value meets the threshold set by the State Bank of Vietnam.', 'HIGH_CREDIT', 1, '1.0.0', 0, 0),
(@rsv, 'MEDIUM-01', 'ai_q_medium_01', 4, 10, 'YES_NO', 'active',
 'Người sử dụng có thể không nhận biết được chủ thể tương tác là hệ thống trí tuệ nhân tạo hoặc nội dung do hệ thống tạo ra không?',
 'Users may not recognize that they are interacting with an AI or AI-generated content.', 'MEDIUM', 1, '1.0.0', 0, 0),
(@rsv, 'MEDIUM-EX-01', 'ai_q_medium_ex_01', 5, 10, 'YES_NO', 'active',
 'Hệ thống chỉ hỗ trợ chỉnh sửa kỹ thuật nhằm cải thiện hình thức nội dung, không tạo nội dung mới và không thay đổi danh tính của chủ thể?',
 'Technical editing only — no new content, no identity change.', 'MEDIUM_EXCLUSION', 1, '1.0.0', 0, 0),
(@rsv, 'MEDIUM-EX-02', 'ai_q_medium_ex_02', 5, 20, 'YES_NO', 'active',
 'Hệ thống hỗ trợ công việc văn phòng mà người sử dụng có thể nhận biết rõ ràng bản chất chức năng là công cụ trí tuệ nhân tạo thông qua bối cảnh sử dụng và không có chức năng mô phỏng, giả lập có khả năng gây nhầm lẫn về danh tính hoặc tính xác thực của sự kiện?',
 'Office productivity tool clearly recognizable as AI; no identity/event simulation.', 'MEDIUM_EXCLUSION', 1, '1.0.0', 0, 0),
(@rsv, 'MEDIUM-EX-03', 'ai_q_medium_ex_03', 5, 30, 'YES_NO', 'active',
 'Hệ thống không tương tác, cung cấp trực tiếp dịch vụ hoặc nội dung ra công chúng, bao gồm cả trường hợp không phát hành ra công chúng thông qua bên thứ ba hoặc nền tảng trung gian?',
 'No direct public interaction / service / content publication, including via third parties.', 'MEDIUM_EXCLUSION', 1, '1.0.0', 0, 0),
(@rsv, 'MEDIUM-EX-04', 'ai_q_medium_ex_04', 5, 40, 'YES_NO', 'active',
 'Hệ thống được sử dụng trong hoạt động nghệ thuật, điện ảnh, trò chơi điện tử hoặc hoạt động sáng tạo khác và bối cảnh công bố thể hiện rõ nội dung mang tính hư cấu?',
 'Art / film / gaming / creative works where publication context clearly shows fiction.', 'MEDIUM_EXCLUSION', 1, '1.0.0', 0, 0),
(@rsv, 'MEDIUM-EX-05', 'ai_q_medium_ex_05', 5, 50, 'YES_NO', 'active',
 'Hệ thống chỉ thực hiện xử lý, phân tích dữ liệu hoặc tối ưu vận hành trong hệ thống kỹ thuật; không tương tác trực tiếp với người sử dụng, không tạo nội dung cung cấp ra công chúng và không trực tiếp tương tác với môi trường vật lý như chức năng điều khiển chính của hệ thống?',
 'Backend data processing / operational optimization only; no direct user interaction, no public content, no physical-environment control as primary function.', 'MEDIUM_EXCLUSION', 1, '1.0.0', 0, 0);

-- ---------------------------------------------------------------------------
-- 7. SEED — Condition groups (ALL / ANY / NONE)
-- ---------------------------------------------------------------------------
INSERT INTO ai_classification_condition_groups (rule_id, parent_group_id, group_logic, sort_order)
VALUES (@r_bank, NULL, 'ALL', 1);
SET @g_bank = LAST_INSERT_ID();

INSERT INTO ai_classification_condition_groups (rule_id, parent_group_id, group_logic, sort_order)
VALUES (@r_credit, NULL, 'ALL', 1);
SET @g_credit = LAST_INSERT_ID();

INSERT INTO ai_classification_condition_groups (rule_id, parent_group_id, group_logic, sort_order)
VALUES (@r_high, NULL, 'ANY', 1);
SET @g_high = LAST_INSERT_ID();

INSERT INTO ai_classification_condition_groups (rule_id, parent_group_id, group_logic, sort_order)
VALUES (@r_medium, NULL, 'ALL', 1);
SET @g_medium_all = LAST_INSERT_ID();

INSERT INTO ai_classification_condition_groups (rule_id, parent_group_id, group_logic, sort_order)
VALUES (@r_medium, NULL, 'NONE', 2);
SET @g_medium_none = LAST_INSERT_ID();

-- ---------------------------------------------------------------------------
-- 8. SEED — Rule conditions
--   ANSWER conditions: answer_code + operator EQ/NEQ + expected_value
--   RULE conditions:   sub_rule_code + operator EQ (sub matches) / NEQ (sub does NOT match)
-- ---------------------------------------------------------------------------
INSERT INTO ai_classification_rule_conditions
    (rule_id, condition_group_id, condition_group, answer_code, operator, expected_value, condition_type, sub_rule_code, sort_order)
VALUES
-- HIGH_BANKING_TRANSACTION: ALL( HIGH-BANK-01=YES, HIGH-BANK-02=YES, HIGH-BANK-03=YES )
(@r_bank, @g_bank, 1, 'HIGH-BANK-01', 'EQ', 'YES', 'ANSWER', NULL, 1),
(@r_bank, @g_bank, 1, 'HIGH-BANK-02', 'EQ', 'YES', 'ANSWER', NULL, 2),
(@r_bank, @g_bank, 1, 'HIGH-BANK-03', 'EQ', 'YES', 'ANSWER', NULL, 3),
-- HIGH_CREDIT_DECISION: ALL( HIGH-CREDIT-01=YES, HIGH-CREDIT-02=YES, HIGH-CREDIT-03=YES )
(@r_credit, @g_credit, 1, 'HIGH-CREDIT-01', 'EQ', 'YES', 'ANSWER', NULL, 1),
(@r_credit, @g_credit, 1, 'HIGH-CREDIT-02', 'EQ', 'YES', 'ANSWER', NULL, 2),
(@r_credit, @g_credit, 1, 'HIGH-CREDIT-03', 'EQ', 'YES', 'ANSWER', NULL, 3),
-- HIGH: ANY( HIGH_BANKING_TRANSACTION, HIGH_CREDIT_DECISION )
(@r_high, @g_high, 1, NULL, 'EQ', NULL, 'RULE', 'HIGH_BANKING_TRANSACTION', 1),
(@r_high, @g_high, 1, NULL, 'EQ', NULL, 'RULE', 'HIGH_CREDIT_DECISION', 2),
-- MEDIUM: ALL( NOT HIGH, MEDIUM-01=YES ) AND NONE( MEDIUM-EX-01..05 = YES )
(@r_medium, @g_medium_all, 1, NULL, 'NEQ', NULL, 'RULE', 'HIGH', 1),
(@r_medium, @g_medium_all, 1, 'MEDIUM-01', 'EQ', 'YES', 'ANSWER', NULL, 2),
(@r_medium, @g_medium_none, 2, 'MEDIUM-EX-01', 'EQ', 'YES', 'ANSWER', NULL, 1),
(@r_medium, @g_medium_none, 2, 'MEDIUM-EX-02', 'EQ', 'YES', 'ANSWER', NULL, 2),
(@r_medium, @g_medium_none, 2, 'MEDIUM-EX-03', 'EQ', 'YES', 'ANSWER', NULL, 3),
(@r_medium, @g_medium_none, 2, 'MEDIUM-EX-04', 'EQ', 'YES', 'ANSWER', NULL, 4),
(@r_medium, @g_medium_none, 2, 'MEDIUM-EX-05', 'EQ', 'YES', 'ANSWER', NULL, 5);

SET FOREIGN_KEY_CHECKS=1;
