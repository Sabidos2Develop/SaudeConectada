<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Http\Request;

require dirname(__DIR__) . '/backend/vendor/autoload.php';

function expectEndpoint(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$application = new Application();
$validPayload = [
    'schema_version' => '1.0',
    'device_id' => 'smartband-01',
    'patient_id' => 'pat-9921',
    'metric' => 'spo2',
    'value' => 98,
    'unit' => '%',
    'timestamp' => '2026-11-17T17:48:29.753Z',
];
$validJson = json_encode($validPayload, JSON_THROW_ON_ERROR);
$jsonHeaders = ['Content-Type' => 'application/json; charset=utf-8'];
$tests = 0;

// A valid message is accepted, but is not reported as persisted.
$acceptedResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', $validJson, $jsonHeaders)
);
$acceptedBody = json_decode($acceptedResponse->body(), true, 512, JSON_THROW_ON_ERROR);

expect($acceptedResponse->statusCode() === 202, 'Mensagem válida deve retornar HTTP 202.');
expect($acceptedResponse->header('Content-Type') === 'application/json; charset=utf-8', 'Resposta deve ser JSON UTF-8.');
expect(($acceptedBody['status'] ?? null) === 'accepted', 'Resposta deve indicar que a mensagem foi aceita.');
expect(($acceptedBody['persisted'] ?? null) === false, 'Resposta não deve afirmar persistência.');
expect(
    is_string($acceptedBody['received_at'] ?? null)
        && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $acceptedBody['received_at']) === 1,
    'Resposta deve incluir received_at em UTC, gerado pelo servidor.'
);
$tests++;

// Missing or unsupported Content-Type is rejected before processing the body.
$missingContentTypeResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', $validJson)
);
expect($missingContentTypeResponse->statusCode() === 415, 'Content-Type ausente deve retornar HTTP 415.');
$tests++;

$unsupportedContentTypeResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', $validJson, ['Content-Type' => 'text/plain'])
);
expect($unsupportedContentTypeResponse->statusCode() === 415, 'Content-Type não suportado deve retornar HTTP 415.');
$tests++;

// Malformed JSON and non-object JSON roots are transport/envelope errors.
$malformedJsonResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', '{"schema_version":', $jsonHeaders)
);
$malformedJsonBody = json_decode($malformedJsonResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expect($malformedJsonResponse->statusCode() === 400, 'JSON malformado deve retornar HTTP 400.');
expect(($malformedJsonBody['error']['code'] ?? null) === 'invalid_json', 'JSON malformado deve ter código invalid_json.');
$tests++;

$arrayRootResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', '[]', $jsonHeaders)
);
$arrayRootBody = json_decode($arrayRootResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expect($arrayRootResponse->statusCode() === 400, 'Raiz JSON que não seja objeto deve retornar HTTP 400.');
expect(($arrayRootBody['error']['code'] ?? null) === 'invalid_payload', 'Raiz JSON inválida deve ter código invalid_payload.');
$tests++;

// Valid JSON that does not comply with SC-TELEMETRY v1.0 returns 422 with safe details.
$invalidPayload = $validPayload;
unset($invalidPayload['patient_id']);
$invalidJson = json_encode($invalidPayload, JSON_THROW_ON_ERROR);
$invalidResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', $invalidJson, $jsonHeaders)
);
$invalidBody = json_decode($invalidResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expect($invalidResponse->statusCode() === 422, 'Mensagem incompatível com o contrato deve retornar HTTP 422.');
expect(
    ($invalidBody['error']['code'] ?? null) === 'telemetry_validation_failed',
    'Erro de validação deve ter código telemetry_validation_failed.'
);
expect(
    is_array($invalidBody['error']['details'] ?? null)
        && ($invalidBody['error']['details'][0]['field'] ?? null) === 'patient_id',
    'Resposta de validação deve apresentar detalhes estruturados sem refletir valores recebidos.'
);
$tests++;

// A known path with another method returns 405 and declares its allowed method.
$wrongMethodResponse = $application->handle(
    new Request('GET', '/api/v1/telemetry')
);
$wrongMethodBody = json_decode($wrongMethodResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expect($wrongMethodResponse->statusCode() === 405, 'Método não permitido deve retornar HTTP 405.');
expect(($wrongMethodBody['error']['code'] ?? null) === 'method_not_allowed', 'Erro de método deve ser padronizado.');
expect($wrongMethodResponse->header('Allow') === 'POST', 'Resposta 405 deve informar o método permitido.');
$tests++;

$notFoundResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry-inexistente', $validJson, $jsonHeaders)
);
expect($notFoundResponse->statusCode() === 404, 'Caminho inexistente deve retornar HTTP 404.');
$tests++;

echo 'OK: ' . $tests . " cenários do endpoint de telemetria.\n";
