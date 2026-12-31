<?php

require_once realpath(__DIR__ . '/contracts/AIProviderInterface.php');
require_once realpath(__DIR__ . '/contracts/AICompletionOptions.php');
require_once realpath(__DIR__ . '/contracts/AICompletionResult.php');
require_once realpath(__DIR__ . '/contracts/AIProviderException.php');
require_once realpath(__DIR__ . '/config/AIConfigRepository.php');
require_once realpath(__DIR__ . '/config/AIControlAnalysisConfig.php');
require_once realpath(__DIR__ . '/config/AIRiskTreatmentConfig.php');
require_once realpath(__DIR__ . '/config/RiskTreatmentSimulationConfig.php');
require_once realpath(__DIR__ . '/config/RiskTreatmentDashboardConfig.php');
require_once realpath(__DIR__ . '/config/RiskTreatmentDecisionFeedbackConfig.php');
require_once realpath(__DIR__ . '/config/RiskTreatmentCalibrationConfig.php');
require_once realpath(__DIR__ . '/models/AIDecisionFeedbackHistory.php');
require_once realpath(__DIR__ . '/client/CurlRequestExecutor.php');
require_once realpath(__DIR__ . '/parser/SafeExtractionEngine.php');
require_once realpath(__DIR__ . '/parser/HtmlResponseParser.php');
require_once realpath(__DIR__ . '/parser/JsonResponseParser.php');
require_once realpath(__DIR__ . '/providers/AnthropicProvider.php');
require_once realpath(__DIR__ . '/providers/OpenAICompatibleProvider.php');
require_once realpath(__DIR__ . '/AIProviderFactory.php');
require_once realpath(__DIR__ . '/prompts/ContextPromptBuilder.php');
require_once realpath(__DIR__ . '/prompts/RecommendationPromptBuilder.php');
require_once realpath(__DIR__ . '/models/Control.php');
require_once realpath(__DIR__ . '/models/ControlCoverage.php');
require_once realpath(__DIR__ . '/models/ControlAIAnalysisHistory.php');
require_once realpath(__DIR__ . '/models/ControlOptimizationScore.php');
require_once realpath(__DIR__ . '/models/PortfolioOptimizationResult.php');
require_once realpath(__DIR__ . '/models/CrossRiskControlScore.php');
require_once realpath(__DIR__ . '/models/RiskTreatmentRecommendation.php');
require_once realpath(__DIR__ . '/models/RiskTreatmentSimulationResult.php');
require_once realpath(__DIR__ . '/models/RiskTreatmentComparisonResult.php');
require_once realpath(__DIR__ . '/prompts/ControlDecompositionPromptBuilder.php');
require_once realpath(__DIR__ . '/services/ControlIntelligenceService.php');
require_once realpath(__DIR__ . '/services/ControlAnalysisService.php');
require_once realpath(__DIR__ . '/services/ControlAnalysisHistoryService.php');
require_once realpath(__DIR__ . '/services/ControlAnalysisDiffService.php');
require_once realpath(__DIR__ . '/services/ControlAnalysisRetentionService.php');
require_once realpath(__DIR__ . '/services/ControlOptimizationService.php');
require_once realpath(__DIR__ . '/services/PortfolioOptimizationService.php');
require_once realpath(__DIR__ . '/services/CrossRiskAggregationService.php');
require_once realpath(__DIR__ . '/services/CrossRiskOptimizationService.php');
require_once realpath(__DIR__ . '/services/AIRiskTreatmentPromptBuilder.php');
require_once realpath(__DIR__ . '/services/AIRiskTreatmentService.php');
require_once realpath(__DIR__ . '/services/RiskTreatmentSimulationService.php');
require_once realpath(__DIR__ . '/services/RiskTreatmentDashboardService.php');
require_once realpath(__DIR__ . '/services/RiskTreatmentDecisionFeedbackService.php');
require_once realpath(__DIR__ . '/services/DecisionFeedbackHistoryService.php');
require_once realpath(__DIR__ . '/services/RiskTreatmentCalibrationService.php');
require_once realpath(__DIR__ . '/services/DecisionPatternDetector.php');
require_once realpath(__DIR__ . '/optimization/ParetoEngine.php');
require_once realpath(__DIR__ . '/optimization/PortfolioOptimizer.php');
require_once realpath(__DIR__ . '/optimization/CrossRiskOptimizer.php');
require_once realpath(__DIR__ . '/models/AIDecisionEvent.php');
require_once realpath(__DIR__ . '/optimization/DecisionLogService.php');
require_once realpath(__DIR__ . '/services/RecommendationService.php');
require_once realpath(__DIR__ . '/helpers.php');
require_once realpath(__DIR__ . '/health.php');

AIConfigRepository::migrateFromLegacyIfNeeded();

if (!class_exists('ClaudeAPIClient', false)) {
    class_alias(AnthropicProvider::class, 'ClaudeAPIClient');
}
