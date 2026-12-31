<?php

declare(strict_types=1);

/**
 * Phase 3A — AI decision log foundation tests.
 *
 * Run: docker compose --env-file .env exec -T mbrisk-web php /var/www/simplerisk/tests/ai_decision_log_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ai/bootstrap.php';
require_once dirname(__DIR__) . '/api/v2/includes/ai_decision.php';

function ai_decision_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

if (!table_exists('decision_log')) {
    $db = db_open();
    $db->exec('
        CREATE TABLE IF NOT EXISTS decision_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            entity_type VARCHAR(50) NOT NULL,
            entity_id INT NULL,
            decision_type VARCHAR(50) NOT NULL,
            before_state JSON NULL,
            after_state JSON NULL,
            ai_recommendation TEXT NULL,
            user_action VARCHAR(50) NULL,
            user_id INT NULL,
            provider VARCHAR(50) NULL,
            model VARCHAR(100) NULL,
            metadata JSON NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_entity(entity_type, entity_id),
            INDEX idx_created(created_at),
            INDEX idx_decision_type(decision_type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ');
    db_close($db);
}

$marker = 'ai_decision_test_' . time();

// Test 1 — feature disabled: no insert
update_setting('ai_decision_log_enabled', '0');

$db = db_open();
$beforeCount = (int) $db->query('SELECT COUNT(*) FROM decision_log')->fetchColumn();
db_close($db);

$disabledEvent = new AIDecisionEvent();
$disabledEvent->entityType = 'ai_recommendation';
$disabledEvent->decisionType = 'ai_generated';
$disabledEvent->aiRecommendation = $marker . '_disabled';
$disabledId = DecisionLogService::log($disabledEvent);

ai_decision_assert($disabledId === 0, 'Test1: feature disabled returns 0');

$db = db_open();
$afterCount = (int) $db->query('SELECT COUNT(*) FROM decision_log')->fetchColumn();
db_close($db);

ai_decision_assert($beforeCount === $afterCount, 'Test1: feature disabled performs no insert');

// Test 2 — feature enabled: ai_generated insert
update_setting('ai_decision_log_enabled', '1');

$generatedEvent = new AIDecisionEvent();
$generatedEvent->entityType = 'ai_recommendation';
$generatedEvent->decisionType = 'ai_generated';
$generatedEvent->aiRecommendation = $marker . '_generated';
$generatedEvent->provider = 'anthropic';
$generatedEvent->model = 'claude-test';
$generatedId = DecisionLogService::log($generatedEvent);

ai_decision_assert($generatedId > 0, 'Test2: feature enabled inserts ai_generated');

$generatedRow = DecisionLogService::findById($generatedId);
ai_decision_assert(
    is_array($generatedRow) && ($generatedRow['decision_type'] ?? '') === 'ai_generated',
    'Test2: inserted row has decision_type ai_generated'
);

// Test 3 — entity lookup
$entityEvent = new AIDecisionEvent();
$entityEvent->entityType = 'risk';
$entityEvent->entityId = 424242;
$entityEvent->decisionType = 'ai_accept';
$entityEvent->userAction = 'accepted';
$entityEvent->metadata = ['recommendation_id' => $generatedId];
$entityLogId = DecisionLogService::log($entityEvent);

ai_decision_assert($entityLogId > 0, 'Test3: entity-linked event inserted');

$entityRows = DecisionLogService::getForEntity('risk', 424242);
ai_decision_assert(count($entityRows) >= 1, 'Test3: getForEntity returns records');
ai_decision_assert(
    ($entityRows[0]['entity_type'] ?? '') === 'risk' && (int) ($entityRows[0]['entity_id'] ?? 0) === 424242,
    'Test3: getForEntity returns matching entity'
);

$recent = DecisionLogService::getRecent(10);
ai_decision_assert(count($recent) >= 1, 'Test3: getRecent returns records');

// Test 4 — RBAC unauthorized user
ai_decision_assert(!ce_ai_decision_user_can_manage(0), 'Test4: unauthorized user cannot manage decisions');

$mapping = ce_ai_decision_action_mapping('accept');
ai_decision_assert(
    $mapping['decision_type'] === 'ai_accept' && $mapping['user_action'] === 'accepted',
    'Test4: accept action mapping is correct'
);

echo "\nAll AI decision log tests passed.\n";
