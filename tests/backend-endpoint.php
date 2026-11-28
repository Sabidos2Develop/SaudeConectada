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
$validPayloads = [
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'spo2',
        'value' => 98,
        'unit' => '%',
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'heart_rate',
        'value' => 85,
        'unit' => 'bpm',
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'temperature',
        'value' => 36.5,
        'unit' => '°C',
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'blood_pressure',
        'value' => [
            'systolic' => 120,
            'diastolic' => 80,
        ],
        'unit' => 'mmHg',
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'fall_sensor',
        'value' => true,
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
    [
        'schema_version' => '1.0',
        'device_id' => 'smartband-01',
        'patient_id' => 'pat-9921',
        'metric' => 'panic_button',
        'value' => false,
        'timestamp' => '2026-11-17T17:48:29.753Z',
    ],
];
$jsonHeaders = ['Content-Type' => 'application/json; charset=utf-8'];
$tests = 0;

// Every metric in SC-TELEMETRY v1.0 must pass through the HTTP endpoint.
foreach ($validPayloads as $payload) {
    $response = $application->handle(
        new Request(
            'POST',
            '/api/v1/telemetry',
            json_encode($payload, JSON_THROW_ON_ERROR),
            $jsonHeaders
        )
    );
    $body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);

    expectEndpoint($response->statusCode() === 202, 'Métrica válida deve retornar HTTP 202: ' . $payload['metric']);
    expectEndpoint(($body['status'] ?? null) === 'accepted', 'Resposta deve indicar aceitação.');
    expectEndpoint(($body['persisted'] ?? null) === false, 'Resposta não deve afirmar persistência.');

    if ($tests === 0) {
        expectEndpoint(
            $response->header('Content-Type') === 'application/json; charset=utf-8',
            'Resposta deve ser JSON UTF-8.'
        );
        expectEndpoint(
            is_string($body['received_at'] ?? null)
                && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $body['received_at']) === 1,
            'Resposta deve incluir received_at em UTC, gerado pelo servidor.'
        );
    }

    $tests++;
}

// Missing or unsupported Content-Type is rejected before processing the body.
$validJson = json_encode($validPayloads[0], JSON_THROW_ON_ERROR);
$missingContentTypeResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', $validJson)
);
expectEndpoint($missingContentTypeResponse->statusCode() === 415, 'Content-Type ausente deve retornar HTTP 415.');
$tests++;

$unsupportedContentTypeResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', $validJson, ['Content-Type' => 'text/plain'])
);
expectEndpoint($unsupportedContentTypeResponse->statusCode() === 415, 'Content-Type não suportado deve retornar HTTP 415.');
$tests++;

// Malformed JSON and non-object JSON roots are transport/envelope errors.
$malformedJsonResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', '{"schema_version":', $jsonHeaders)
);
$malformedJsonBody = json_decode($malformedJsonResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($malformedJsonResponse->statusCode() === 400, 'JSON malformado deve retornar HTTP 400.');
expectEndpoint(($malformedJsonBody['error']['code'] ?? null) === 'invalid_json', 'JSON malformado deve ter código invalid_json.');
$tests++;

$arrayRootResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', '[]', $jsonHeaders)
);
$arrayRootBody = json_decode($arrayRootResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($arrayRootResponse->statusCode() === 400, 'Raiz JSON que não seja objeto deve retornar HTTP 400.');
expectEndpoint(($arrayRootBody['error']['code'] ?? null) === 'invalid_payload', 'Raiz JSON inválida deve ter código invalid_payload.');
$tests++;

// Valid JSON that does not comply with SC-TELEMETRY v1.0 returns 422 with safe details.
$invalidPayload = $validPayloads[0];
unset($invalidPayload['patient_id']);
$invalidJson = json_encode($invalidPayload, JSON_THROW_ON_ERROR);
$invalidResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry', $invalidJson, $jsonHeaders)
);
$invalidBody = json_decode($invalidResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectEndpoint($invalidResponse->statusCode() === 422, 'Mensagem incompatível com o contrato deve retornar HTTP 422.');
expectEndpoint(
    ($invalidBody['error']['code'] ?? null) === 'telemetry_validation_failed',
    'Erro de validação deve ter código telemetry_validation_failed.'
);
expectEndpoint(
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
expectEndpoint($wrongMethodResponse->statusCode() === 405, 'Método não permitido deve retornar HTTP 405.');
expectEndpoint(($wrongMethodBody['error']['code'] ?? null) === 'method_not_allowed', 'Erro de método deve ser padronizado.');
expectEndpoint($wrongMethodResponse->header('Allow') === 'POST', 'Resposta 405 deve informar o método permitido.');
$tests++;

// Unknown paths remain 404.
$notFoundResponse = $application->handle(
    new Request('POST', '/api/v1/telemetry-inexistente', $validJson, $jsonHeaders)
);
expectEndpoint($notFoundResponse->statusCode() === 404, 'Caminho inexistente deve retornar HTTP 404.');
$tests++;

echo 'OK: ' . $tests . " cenários do endpoint de telemetria.\n";
