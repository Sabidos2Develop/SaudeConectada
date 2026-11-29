<?php

declare(strict_types=1);

function alertSocketExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{status:int,body:array<string,mixed>} */
function alertSocketRequest(string $method, string $path, ?array $body = null): array
{
    $headers = ['Accept: application/json'];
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
    alertSocketExpect(is_string($response), 'Servidor HTTP não retornou corpo para ' . $method . ' ' . $path . '.');

    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+\s+([0-9]{3})\b/', $header, $matches) === 1) {
            $status = (int) $matches[1];
        }
    }
    alertSocketExpect($status > 0, 'Resposta HTTP sem status reconhecível.');

    $decoded = json_decode($response, true);
    alertSocketExpect(is_array($decoded), 'Resposta HTTP não contém JSON válido para ' . $method . ' ' . $path . '.');

    return ['status' => $status, 'body' => $decoded];
}

$from = rawurlencode('2026-11-28T00:00:00.000000Z');
$to = rawurlencode('2026-11-30T00:00:00.000000Z');
$listPath = '/api/v1/alerts?patient_id=socket-synthetic-patient&from=' . $from . '&to=' . $to;

$list = alertSocketRequest('GET', $listPath);
alertSocketExpect($list['status'] === 401, 'GET /api/v1/alerts deve negar acesso anônimo via socket.');
alertSocketExpect(($list['body']['error']['code'] ?? null) === 'unauthenticated', 'Listagem anônima deve retornar o código unauthenticated.');

$detail = alertSocketRequest('GET', '/api/v1/alerts/detail?alert_id=1');
alertSocketExpect($detail['status'] === 401, 'GET /api/v1/alerts/detail deve negar acesso anônimo via socket.');

$review = alertSocketRequest('POST', '/api/v1/alerts/review', [
    'alert_id' => '1',
    'target_status' => 'acknowledged',
    'justification' => 'Tentativa sintética sem autenticação.',
]);
alertSocketExpect($review['status'] === 401, 'POST /api/v1/alerts/review deve negar acesso anônimo via socket.');

$emptyPatient = alertSocketRequest(
    'GET',
    '/api/v1/alerts?patient_id=%20%20&from=' . $from . '&to=' . $to
);
alertSocketExpect($emptyPatient['status'] === 400, 'patient_id em branco deve ser recusado antes de consultar autorização.');

$invalidCalendar = alertSocketRequest(
    'GET',
    '/api/v1/alerts?patient_id=socket-synthetic-patient&from=2026-02-30T00%3A00%3A00Z&to=' . $to
);
alertSocketExpect($invalidCalendar['status'] === 400, 'Data calendárica inválida deve ser recusada via HTTP real.');

echo "OK: alert list/detail/review anonymous denial and invalid HTTP query contracts via PHP socket.\n";
