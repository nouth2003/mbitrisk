<?php

declare(strict_types=1);

require_once realpath(__DIR__ . '/_require_admin_api.php');
require_once realpath(__DIR__ . '/../includes/risk_matrix.php');
require_once realpath(__DIR__ . '/../includes/risk_level_method.php');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$validate_csrf = ($method === 'POST' || $method === 'PUT' || $method === 'DELETE');
api_require_admin_actor($validate_csrf);

try {
    if ($method === 'GET') {
        $dimension = isset($_GET['dimension']) ? risk_matrix_normalize_dimension((string) $_GET['dimension']) : null;
        $value = isset($_GET['value']) ? (int) $_GET['value'] : null;
        if ($value === null && isset($_GET['likelihood'])) {
            $value = (int) $_GET['likelihood'];
            $dimension = $dimension ?? RISK_MATRIX_DIMENSION_LIKELIHOOD;
        }

        if (isset($_GET['preview_layered'])) {
            $likelihood = isset($_GET['likelihood']) ? (int) $_GET['likelihood'] : 0;
            $impact = isset($_GET['impact']) ? (int) $_GET['impact'] : 0;
            $score = isset($_GET['score']) ? (float) $_GET['score'] : 0;
            echo json_encode(risk_matrix_layered_preview($likelihood, $impact, $score));
            exit;
        }

        if (isset($_GET['preview'])) {
            $score = isset($_GET['score']) ? (float) $_GET['score'] : 0;
            $dimension = $dimension ?? RISK_MATRIX_DIMENSION_LIKELIHOOD;
            $value = $value ?? (isset($_GET['likelihood']) ? (int) $_GET['likelihood'] : 0);
            echo json_encode([
                'success' => true,
                'preview' => risk_matrix_preview($dimension, $value, $score),
            ]);
            exit;
        }

        if ($dimension !== null && $value !== null) {
            echo json_encode(risk_matrix_api_get_payload($dimension, $value));
            exit;
        }

        echo json_encode(risk_matrix_api_get_payload());
        exit;
    }

    if ($method === 'POST') {
        $raw = file_get_contents('php://input');
        $body = json_decode($raw ?: '{}', true);
        if (!is_array($body)) {
            $body = $_POST;
        }

        $dimension = isset($body['dimension'])
            ? risk_matrix_normalize_dimension((string) $body['dimension'])
            : RISK_MATRIX_DIMENSION_LIKELIHOOD;

        if (!empty($body['preview'])) {
            $value = (int) ($body['value'] ?? $body['likelihood'] ?? 0);
            $score = $body['score'] ?? 0;
            echo json_encode([
                'success' => true,
                'preview' => risk_matrix_preview($dimension, $value, $score),
            ]);
            exit;
        }

        if (isset($body['action']) && $body['action'] === 'delete' && !empty($body['id'])) {
            $ok = delete_risk_matrix_rule((int) $body['id']);
            $payload = risk_matrix_api_get_payload();
            echo json_encode([
                'success' => $ok,
                'matrix' => $payload['matrix'] ?? [],
                'matrix_by_dimension' => $payload['matrix_by_dimension'] ?? [],
            ]);
            exit;
        }

        if (isset($body['rules']) && is_array($body['rules'])) {
            $value = (int) ($body['value'] ?? $body['likelihood'] ?? 0);
            $result = save_risk_matrix_rules_for_value($dimension, $value, $body['rules']);
            $payload = risk_matrix_api_get_payload();
            echo json_encode(array_merge(
                [
                    'matrix' => $payload['matrix_by_dimension'][$dimension] ?? $payload['matrix'] ?? [],
                    'matrix_by_dimension' => $payload['matrix_by_dimension'] ?? [],
                ],
                $result
            ));
            exit;
        }

        if (isset($body['matrix']) && is_array($body['matrix'])) {
            $result = save_risk_matrix_rules_bulk($body['matrix'], $dimension);
            echo json_encode(array_merge(
                risk_matrix_api_get_payload(),
                $result
            ));
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid request body.']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
