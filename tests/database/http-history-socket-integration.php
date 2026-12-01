<?php

declare(strict_types=1);

use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Persistence\Telemetry\PdoTelemetryRepository;
use SaudeConectada\Backend\Security\UserSessionService;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function expectHistorySocket(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{status:int,headers:list<string>,body:array<string,mixed>} */
function historyHttpGet(string $url, ?string $sessionToken = null): array
{
    $headers = "Accept: application/json\r\n";
    if ($sessionToken !== null) {
        $cookieName = (new UserSessionService())->cookieName();
        $headers .= 'Cookie: ' . $cookieName . '=' . $sessionToken . "\r\n";
    }
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 5,
            'ignore_errors' => true,
            'header' => $headers,
        ],
    ]);
    $raw = file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    if ($raw === false) {
        throw new RuntimeException('A requisição HTTP pelo socket falhou.');
    }

    preg_match('/^HTTP\/\S+\s+(\d{3})/', $headers[0] ?? '', $matches);
    $status = isset($matches[1]) ? (int) $matches[1] : 0;
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new RuntimeException('A resposta HTTP não contém um objeto JSON.');
    }

    return ['status' => $status, 'headers' => $headers, 'body' => $decoded];
}

$baseUrl = getenv('HISTORY_HTTP_BASE_URL') ?: 'http://127.0.0.1:8080';
$pdo = PdoConnectionFactory::fromEnvironment();
$repository = new PdoTelemetryRepository(
    static fn (): PDO => PdoConnectionFactory::fromEnvironment()
);
$token = bin2hex(random_bytes(6));
$deviceId = 'qa-history-socket-' . $token;
$patientMetrics = 'qa-history-six-' . $token;
$patientBounds = 'qa-history-bounds-' . $token;
$patientPages = 'qa-history-pages-' . $token;
$userId = 'qa-history-user-' . $token;
$grantorId = 'qa-history-admin-' . $token;
$sessionToken = bin2hex(random_bytes(32));
$receivedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
$idsByPatient = [$patientMetrics => [], $patientBounds => [], $patientPages => []];

$insert = static function (
    string $patient,
    string $metric,
    string $valueJson,
    ?string $unit,
    string $measuredAt
) use ($repository, $deviceId, $receivedAt): string {
    $id = $repository->persist([
        'schema_version' => '1.0',
        'device_id' => $deviceId,
        'patient_id' => $patient,
        'metric' => $metric,
        'value_json' => $valueJson,
        'unit' => $unit,
        'measured_at_utc' => $measuredAt,
        'received_at_utc' => $receivedAt,
    ]);
    return $id;
};

try {
    $insertUser = $pdo->prepare(
        'INSERT INTO users (user_id, login_identifier, display_name, password_hash, role, status, created_at_utc, updated_at_utc)
         VALUES (:user_id, :login_identifier, :display_name, :password_hash, :role, \'active\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    foreach ([
        [$userId, 'qa-history-user-' . $token, 'QA History User', 'health_professional'],
        [$grantorId, 'qa-history-admin-' . $token, 'QA History Admin', 'administrator'],
    ] as [$id, $login, $name, $role]) {
        $insertUser->execute([
            'user_id' => $id, 'login_identifier' => $login, 'display_name' => $name,
            'password_hash' => password_hash('synthetic-only-password', PASSWORD_DEFAULT), 'role' => $role,
        ]);
    }
    $session = $pdo->prepare(
        'INSERT INTO user_sessions
            (session_token_hash, user_id, created_at_utc, last_activity_at_utc, idle_expires_at_utc, absolute_expires_at_utc)
         VALUES (:token_hash, :user_id, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6),
            DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 30 MINUTE), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 12 HOUR))'
    );
    $session->bindValue(':token_hash', hash('sha256', $sessionToken, true), PDO::PARAM_LOB);
    $session->bindValue(':user_id', $userId, PDO::PARAM_STR);
    $session->execute();
    $grant = $pdo->prepare(
        'INSERT INTO user_patient_access
            (user_id, patient_id, can_read, can_review_alerts, can_manage_patient, is_active,
             granted_by_user_id, created_at_utc, updated_at_utc)
         VALUES (:user_id, :patient_id, 1, 0, 0, 1, :grantor, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    foreach ([$patientMetrics, $patientBounds, $patientPages] as $patientId) {
        $grant->execute(['user_id' => $userId, 'patient_id' => $patientId, 'grantor' => $grantorId]);
    }

    $anonymousProbe = historyHttpGet(
        rtrim($baseUrl, '/') . '/api/v1/telemetry?' . http_build_query([
            'patient_id' => $patientMetrics,
            'from' => '2026-11-17T00:00:00Z',
            'to' => '2026-11-18T00:00:00Z',
        ], '', '&', PHP_QUERY_RFC3986)
    );
    expectHistorySocket($anonymousProbe['status'] === 401, 'Histórico real por socket deve negar sessão ausente.');

    $metricFixtures = [
        ['spo2', '98', '%', 98],
        ['heart_rate', '72', 'bpm', 72],
        ['temperature', '36.5', '°C', 36.5],
        ['blood_pressure', '{"systolic":120,"diastolic":80}', 'mmHg', ['systolic' => 120, 'diastolic' => 80]],
        ['fall_sensor', 'true', null, true],
        ['panic_button', 'false', null, false],
    ];
    foreach ($metricFixtures as [$metric, $json, $unit]) {
        $insert($patientMetrics, $metric, $json, $unit, '2026-11-17 17:48:30.000000');
    }

    $insert($patientBounds, 'spo2', '80', '%', '2026-11-17 17:48:29.752999');
    $fromId = $insert($patientBounds, 'spo2', '81', '%', '2026-11-17 17:48:29.753000');
    $insert($patientBounds, 'spo2', '82', '%', '2026-11-17 17:48:30.000000');
    $toId = $insert($patientBounds, 'spo2', '83', '%', '2026-11-17 17:48:31.000000');
    $insert($patientBounds, 'spo2', '84', '%', '2026-11-17 17:48:31.000001');

    $tieIds = [];
    for ($i = 0; $i < 5; $i++) {
        $tieIds[] = $insert($patientPages, 'heart_rate', (string) (60 + $i), 'bpm', '2026-11-17 17:48:30.000000');
    }

    $query = static function (array $params) use ($baseUrl, $sessionToken): array {
        return historyHttpGet(
            rtrim($baseUrl, '/') . '/api/v1/telemetry?' .
            http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            $sessionToken
        );
    };
    $common = [
        'from' => '2026-11-17T17:48:29.753000Z',
        'to' => '2026-11-17T17:48:31.000000Z',
    ];

    foreach ($metricFixtures as [$metric, $json, $unit, $expectedValue]) {
        $response = $query($common + ['patient_id' => $patientMetrics, 'metric' => $metric]);
        expectHistorySocket($response['status'] === 200, 'HTTP socket deve retornar 200 para ' . $metric . '.');
        expectHistorySocket(($response['body']['pagination']['total'] ?? null) === 1, 'Filtro deve retornar exatamente um registro para ' . $metric . '.');
        $record = $response['body']['data'][0] ?? [];
        expectHistorySocket(($record['metric'] ?? null) === $metric, 'Métrica retornada incorreta: ' . $metric . '.');
        expectHistorySocket(($record['value'] ?? null) === $expectedValue, 'Tipo/valor JSON foi alterado para ' . $metric . '.');
        expectHistorySocket(($record['unit'] ?? null) === $unit, 'Unidade incorreta para ' . $metric . '.');
    }

    $bounds = $query($common + ['patient_id' => $patientBounds, 'per_page' => 10]);
    $boundsIds = array_column($bounds['body']['data'] ?? [], 'id');
    expectHistorySocket($bounds['status'] === 200, 'Consulta das bordas deve retornar HTTP 200.');
    expectHistorySocket(count($boundsIds) === 2, 'Somente from e o registro interno devem entrar na janela [from,to).');
    expectHistorySocket(in_array($fromId, $boundsIds, true), 'Registro exatamente em from deve ser incluído.');
    expectHistorySocket(!in_array($toId, $boundsIds, true), 'Registro exatamente em to deve ser excluído.');

    $allPages = [];
    $pageOne = $query($common + ['patient_id' => $patientPages, 'per_page' => 2, 'page' => 1]);
    $pageTwo = $query($common + ['patient_id' => $patientPages, 'per_page' => 2, 'page' => 2]);
    $pageThree = $query($common + ['patient_id' => $patientPages, 'per_page' => 2, 'page' => 3]);
    $pageFour = $query($common + ['patient_id' => $patientPages, 'per_page' => 2, 'page' => 4]);
    foreach ([$pageOne, $pageTwo, $pageThree, $pageFour] as $pageResponse) {
        expectHistorySocket($pageResponse['status'] === 200, 'Cada página deve retornar HTTP 200.');
        $allPages = array_merge($allPages, array_column($pageResponse['body']['data'] ?? [], 'id'));
    }
    $expectedOrder = array_reverse($tieIds);
    expectHistorySocket($allPages === $expectedOrder, 'União das páginas deve corresponder ao conjunto completo em ordem id DESC, sem lacunas ou duplicações.');
    expectHistorySocket(($pageThree['body']['pagination']['total_pages'] ?? null) === 3, 'total_pages deve refletir três páginas.');
    expectHistorySocket(($pageFour['body']['data'] ?? null) === [], 'Página além da última deve ser vazia.');

    $patientInjection = $query($common + ['patient_id' => "' OR 1=1 --"]);
    expectHistorySocket($patientInjection['status'] === 403, 'Tentativa de consultar paciente sem concessão deve ser negada via HTTP real.');

    $metricInjection = $query($common + ['patient_id' => $patientMetrics, 'metric' => "spo2' OR '1'='1"]);
    expectHistorySocket($metricInjection['status'] === 400, 'Payload SQL em metric deve ser rejeitado com HTTP 400.');
    $pageInjection = $query($common + ['patient_id' => $patientMetrics, 'page' => '1 OR 1=1']);
    expectHistorySocket($pageInjection['status'] === 400, 'Payload SQL em page deve ser rejeitado com HTTP 400.');
    $perPageInjection = $query($common + ['patient_id' => $patientMetrics, 'per_page' => '1; DROP TABLE telemetry_records']);
    expectHistorySocket($perPageInjection['status'] === 400, 'Payload SQL em per_page deve ser rejeitado com HTTP 400.');

    foreach ([$pageOne, $bounds] as $response) {
        $contentType = implode("\n", $response['headers']);
        expectHistorySocket(stripos($contentType, 'Content-Type: application/json') !== false, 'Resposta HTTP deve declarar application/json.');
    }

    echo "OK: HTTP real via socket; seis métricas/tipos, [from,to), paginação completa, última página e entradas maliciosas.\n";
} finally {
    $cleanup = $pdo->prepare('DELETE FROM telemetry_records WHERE device_id = :device_id');
    $cleanup->execute([':device_id' => $deviceId]);
    $pdo->prepare('DELETE FROM user_patient_access WHERE user_id = :user_id')->execute(['user_id' => $userId]);
    $pdo->prepare('DELETE FROM user_sessions WHERE user_id = :user_id')->execute(['user_id' => $userId]);
    $pdo->prepare('DELETE FROM users WHERE user_id IN (:user_id, :grantor_id)')
        ->execute(['user_id' => $userId, 'grantor_id' => $grantorId]);
}
