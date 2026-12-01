<?php

declare(strict_types=1);

function patientSocketExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{status:int,body:array<string,mixed>,headers:list<string>} */
function patientSocketRequest(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
{
    $headers = array_merge(['Accept: application/json'], $extraHeaders);
    $content = '';
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $content = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $content,
            'ignore_errors' => true,
            'timeout' => 5,
        ],
    ]);
    $response = file_get_contents('http://127.0.0.1:8080' . $path, false, $context);
    patientSocketExpect(is_string($response), 'Servidor HTTP não retornou corpo para ' . $method . ' ' . $path . '.');

    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+\s+([0-9]{3})\b/', $header, $matches) === 1) {
            $status = (int) $matches[1];
        }
    }
    patientSocketExpect($status > 0, 'Resposta HTTP sem status reconhecível.');

    $decoded = $response === '' ? [] : json_decode($response, true);
    patientSocketExpect(is_array($decoded), 'Resposta HTTP não contém JSON válido.');

    return ['status' => $status, 'body' => $decoded, 'headers' => $http_response_header ?? []];
}

$anonymousCases = [
    ['GET', '/api/v1/patients', null],
    ['GET', '/api/v1/patients/detail?patient_id=socket-patient', null],
    ['POST', '/api/v1/patients', ['patient_id' => 'socket-patient', 'display_name' => 'Paciente Sintético']],
    ['PUT', '/api/v1/patients', ['patient_id' => 'socket-patient', 'display_name' => 'Paciente Sintético', 'status' => 'inactive']],
];

foreach ($anonymousCases as [$method, $path, $body]) {
    $response = patientSocketRequest($method, $path, $body ?? null);
    patientSocketExpect($response['status'] === 401, $method . ' ' . $path . ' deve negar acesso anônimo via socket.');
    patientSocketExpect(($response['body']['error']['code'] ?? null) === 'unauthenticated', 'Negação anônima deve usar código unauthenticated.');
}

// The query parser must retain legacy controls in patient_id, then let auth fail closed.
$legacyControlId = "\tsocket-patient\n";
$legacyDetail = patientSocketRequest(
    'GET',
    '/api/v1/patients/detail?patient_id=' . rawurlencode($legacyControlId)
);
patientSocketExpect(
    $legacyDetail['status'] === 401,
    'patient_id com controles percent-encoded deve chegar ao controlador sem ser normalizado.'
);

$origin = 'http://127.0.0.1:5500';
$putPreflight = patientSocketRequest('OPTIONS', '/api/v1/patients', null, [
    'Origin: ' . $origin,
    'Access-Control-Request-Method: PUT',
    'Access-Control-Request-Headers: content-type',
]);
patientSocketExpect($putPreflight['status'] === 204, 'Preflight PUT de pacientes deve retornar 204.');
patientSocketExpect(
    in_array('Access-Control-Allow-Methods: GET, POST, PUT', $putPreflight['headers'], true),
    'CORS de pacientes deve expor GET, POST e PUT.'
);

$telemetryPutPreflight = patientSocketRequest('OPTIONS', '/api/v1/telemetry', null, [
    'Origin: ' . $origin,
    'Access-Control-Request-Method: PUT',
]);
patientSocketExpect($telemetryPutPreflight['status'] === 405, 'CORS não deve habilitar PUT em telemetria.');

echo "OK: patient routes anonymous denial and route-scoped CORS via PHP HTTP socket.\n";
