<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Persistence\Telemetry\PersistenceUnavailableException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryQueryException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryRepositoryInterface;

require dirname(__DIR__) . '/backend/vendor/autoload.php';

function expectHistory(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class HistoryTestAccessContext implements AlertAccessContextInterface
{
    public function authenticatedActorId(): ?string { return 'history-test-user'; }
    public function canAccessPatient(string $patientId): bool { return $patientId === 'pat-9921'; }
    public function canReviewAlerts(string $patientId): bool { return false; }
}

final class HistoryTestRepository implements TelemetryRepositoryInterface
{
    /** @var list<array<string, mixed>> */
    private array $records;

    /** @var array<string, mixed>|null */
    public ?array $lastQuery = null;

    public int $calls = 0;

    /** @param list<array<string, mixed>> $records */
    public function __construct(array $records)
    {
        $this->records = $records;
    }

    public function persist(array $record): string
    {
        return '1';
    }

    public function addRecord(array $record): void
    {
        $this->records[] = $record;
    }

    public function findHistory(
        string $patientId,
        string $fromUtc,
        string $toUtc,
        ?string $metric,
        ?string $deviceId,
        int $limit,
        int $offset
    ): array {
        $this->calls++;
        $this->lastQuery = compact('patientId', 'fromUtc', 'toUtc', 'metric', 'deviceId', 'limit', 'offset');

        $from = str_replace(' ', 'T', $fromUtc) . 'Z';
        $to = str_replace(' ', 'T', $toUtc) . 'Z';
        $filtered = array_values(array_filter(
            $this->records,
            static fn (array $record): bool =>
                $record['patient_id'] === $patientId
                && $record['measured_at'] >= $from
                && $record['measured_at'] < $to
                && ($metric === null || $record['metric'] === $metric)
                && ($deviceId === null || $record['device_id'] === $deviceId)
        ));

        usort($filtered, static function (array $left, array $right): int {
            $timeOrder = strcmp($right['measured_at'], $left['measured_at']);
            if ($timeOrder !== 0) {
                return $timeOrder;
            }

            $leftId = (string) $left['id'];
            $rightId = (string) $right['id'];
            if (strlen($leftId) !== strlen($rightId)) {
                return strlen($rightId) <=> strlen($leftId);
            }

            return strcmp($rightId, $leftId);
        });

        return [
            'records' => array_slice($filtered, $offset, $limit),
            'total' => count($filtered),
        ];
    }
}


final class HistoryUnavailableRepository implements TelemetryRepositoryInterface
{
    public function persist(array $record): string
    {
        return '1';
    }

    public function findHistory(string $patientId, string $fromUtc, string $toUtc, ?string $metric, ?string $deviceId, int $limit, int $offset): array
    {
        throw new PersistenceUnavailableException('database not available');
    }
}

final class HistoryFailedRepository implements TelemetryRepositoryInterface
{
    public function persist(array $record): string
    {
        return '1';
    }

    public function findHistory(string $patientId, string $fromUtc, string $toUtc, ?string $metric, ?string $deviceId, int $limit, int $offset): array
    {
        throw new TelemetryQueryException('query failed');
    }
}

/** @return array<string, mixed> */
function historyRecord(
    string $id,
    string $patient,
    string $metric,
    mixed $value,
    string $measuredAt,
    string $deviceId = 'smartband-01'
): array {
    return [
        'id' => $id,
        'schema_version' => '1.0',
        'device_id' => $deviceId,
        'patient_id' => $patient,
        'metric' => $metric,
        'value' => $value,
        'unit' => match ($metric) {
            'spo2' => '%',
            'heart_rate' => 'bpm',
            'temperature' => '°C',
            'blood_pressure' => 'mmHg',
            default => null,
        },
        'measured_at' => $measuredAt,
        'received_at' => '2026-11-17T17:48:30.123456Z',
    ];
}

$timestamp = '2026-11-17T17:48:29.753000Z';
$repository = new HistoryTestRepository([
    historyRecord('9007199254740993', 'pat-9921', 'spo2', 98, $timestamp),
    historyRecord('9007199254740994', 'pat-9921', 'blood_pressure', (object) ['systolic' => 120, 'diastolic' => 80], $timestamp, 'smartband-02'),
    historyRecord('9007199254740992', 'pat-9921', 'fall_sensor', true, '2026-11-16T17:48:29.753000Z'),
    historyRecord('9007199254740995', 'pat-other', 'spo2', 70, $timestamp),
]);
$application = new Application(
    telemetryRepository: $repository,
    alertAccessContext: new HistoryTestAccessContext()
);
$tests = 0;

$query = 'patient_id=pat-9921&from=2026-11-01T03%3A00%3A00%2B03%3A00&to=2026-11-30T00%3A00%3A00Z&per_page=2';
$response = $application->handle(new Request('GET', '/api/v1/telemetry?' . $query));
$body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
expectHistory($response->statusCode() === 200, 'Consulta válida deve retornar HTTP 200.');
expectHistory(array_column($body['data'], 'id') === ['9007199254740994', '9007199254740993'], 'Ordenação deve usar timestamp DESC e BIGINT id DESC sem perda de precisão.');
expectHistory($body['data'][0]['value'] === ['systolic' => 120, 'diastolic' => 80], 'Pressão arterial deve continuar como objeto JSON.');
expectHistory($body['data'][1]['value'] === 98, 'Valor numérico deve continuar numérico.');
expectHistory($body['pagination'] === ['page' => 1, 'per_page' => 2, 'total' => 3, 'total_pages' => 2], 'Paginação deve incluir os valores solicitados e total correto.');
expectHistory($repository->lastQuery['fromUtc'] === '2026-11-01 00:00:00.000000', 'from com offset deve ser normalizado para UTC.');
expectHistory($repository->lastQuery['toUtc'] === '2026-11-30 00:00:00.000000', 'to deve ser normalizado para UTC.');
$tests++;

$pageTwo = $application->handle(new Request(
    'GET',
    '/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&page=2&per_page=2'
));
$pageTwoBody = json_decode($pageTwo->body(), true, 512, JSON_THROW_ON_ERROR);
expectHistory(array_column($pageTwoBody['data'], 'id') === ['9007199254740992'], 'Página seguinte deve retornar o próximo registro sem repetição.');
expectHistory($pageTwoBody['data'][0]['value'] === true, 'Evento deve preservar valor booleano.');
$tests++;

$deviceFilter = $application->handle(new Request(
    'GET',
    '/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&device_id=smartband-01'
));
$deviceBody = json_decode($deviceFilter->body(), true, 512, JSON_THROW_ON_ERROR);
expectHistory($deviceFilter->statusCode() === 200, 'Filtro por dispositivo deve retornar HTTP 200.');
expectHistory(array_column($deviceBody['data'], 'metric') === ['spo2', 'fall_sensor'], 'Filtro por dispositivo deve excluir medições de outros dispositivos.');
expectHistory($deviceBody['pagination']['total'] === 2, 'COUNT deve aplicar o filtro de dispositivo.');
$tests++;

$minimumDeviceId = 'x';
$maximumDeviceId = str_repeat('é', 128);
$repository->addRecord(historyRecord('9007199254740996', 'pat-9921', 'heart_rate', 97, $timestamp, $minimumDeviceId));
$repository->addRecord(historyRecord('9007199254740997', 'pat-9921', 'heart_rate', 96, $timestamp, $maximumDeviceId));

foreach ([
    [$minimumDeviceId, '9007199254740996'],
    [$maximumDeviceId, '9007199254740997'],
] as [$boundaryDeviceId, $expectedRecordId]) {
    $boundaryResponse = $application->handle(new Request(
        'GET',
        '/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&device_id=' . rawurlencode($boundaryDeviceId)
    ));
    $boundaryBody = json_decode($boundaryResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHistory($boundaryResponse->statusCode() === 200, 'device_id com comprimento entre 1 e 128 caracteres deve ser aceito.');
    expectHistory(array_column($boundaryBody['data'], 'id') === [$expectedRecordId], 'Filtro deve preservar o identificador de dispositivo no limite testado.');
    $tests++;
}

$metricFilter = $application->handle(new Request(
    'GET',
    '/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&metric=spo2'
));
$metricBody = json_decode($metricFilter->body(), true, 512, JSON_THROW_ON_ERROR);
expectHistory(array_column($metricBody['data'], 'metric') === ['spo2'], 'Filtro opcional de métrica deve ser aplicado.');
expectHistory($metricBody['pagination']['per_page'] === 20, 'per_page padrão deve ser 20.');
expectHistory($metricBody['pagination']['page'] === 1, 'page padrão deve ser 1.');
$tests++;


foreach (['spo2', 'heart_rate', 'temperature', 'blood_pressure', 'fall_sensor', 'panic_button'] as $supportedMetric) {
    $supportedResponse = $application->handle(new Request(
        'GET',
        '/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&metric=' . $supportedMetric
    ));
    expectHistory($supportedResponse->statusCode() === 200, 'Métrica permitida deve ser aceita: ' . $supportedMetric);
}
$tests++;

$empty = $application->handle(new Request(
    'GET',
    '/api/v1/telemetry?patient_id=pat-9921&from=2020-01-01T00%3A00%3A00Z&to=2020-01-02T00%3A00%3A00Z'
));
$emptyBody = json_decode($empty->body(), true, 512, JSON_THROW_ON_ERROR);
expectHistory($empty->statusCode() === 200, 'Consulta autorizada sem dados deve retornar HTTP 200.');
expectHistory($emptyBody['data'] === [], 'Consulta autorizada sem dados deve retornar data vazia.');
expectHistory($emptyBody['pagination']['total'] === 0 && $emptyBody['pagination']['total_pages'] === 0, 'Paginação vazia deve apresentar total e páginas iguais a zero.');
$tests++;

$beforeForbidden = $repository->calls;
$forbidden = $application->handle(new Request(
    'GET',
    '/api/v1/telemetry?patient_id=pat-other&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z'
));
expectHistory($forbidden->statusCode() === 403, 'Usuário autenticado sem grant do paciente deve receber HTTP 403.');
expectHistory($repository->calls === $beforeForbidden, 'Paciente fora do escopo não pode consultar o repository.');

$anonymousApplication = new Application(telemetryRepository: $repository);
$beforeAnonymous = $repository->calls;
$anonymousHistory = $anonymousApplication->handle(new Request(
    'GET',
    '/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z'
));
expectHistory($anonymousHistory->statusCode() === 401, 'Histórico deve negar usuário anônimo.');
expectHistory($repository->calls === $beforeAnonymous, 'Usuário anônimo não pode consultar o repository.');
$tests++;

$deviceIdTooLong = rawurlencode(str_repeat('é', 129));

$invalidQueries = [
    ['/api/v1/telemetry?patient_id=pat-9921', 'Parâmetros from e to obrigatórios.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00&to=2026-11-30T00%3A00%3A00Z', 'from exige timezone.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=2026-02-30T00%3A00%3A00Z&to=2026-03-01T00%3A00%3A00Z', 'Data civil inválida deve ser rejeitada.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=2026-11-30T00%3A00%3A00Z&to=2026-11-01T00%3A00%3A00Z', 'Intervalo invertido deve ser rejeitado.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=2026-01-01T00%3A00%3A00Z&to=2026-04-02T00%3A00%3A00Z', 'Intervalo superior a 90 dias deve ser rejeitado.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=1000-01-01T00%3A00%3A00%2B23%3A00&to=1000-01-02T00%3A00%3A00Z', 'A normalização UTC não pode sair do intervalo DATETIME do MariaDB.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&metric=temperature%20OR%201%3D1', 'Métrica desconhecida deve ser rejeitada.'],
    ['/api/v1/telemetry?patient_id=pat-9921&device_id=%20&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z', 'device_id vazio deve ser rejeitado.'],
    ['/api/v1/telemetry?patient_id=pat-9921&device_id=' . $deviceIdTooLong . '&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z', 'device_id acima de 128 caracteres Unicode deve ser rejeitado.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&page=0', 'page zero deve ser rejeitada.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&per_page=101', 'per_page acima de 100 deve ser rejeitado.'],
    ['/api/v1/telemetry?patient_id=pat-9921&patient_id=pat-other&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z', 'Parâmetro repetido deve ser rejeitado.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&unexpected=1', 'Parâmetro desconhecido deve ser rejeitado.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&page=999999999999999999999', 'Overflow de inteiro deve ser rejeitado.'],
    ['/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&bad=%ZZ', 'Percent-encoding malformado deve ser rejeitado.'],
];
$beforeInvalid = $repository->calls;
foreach ($invalidQueries as [$uri, $message]) {
    $invalid = $application->handle(new Request('GET', $uri));
    $invalidBody = json_decode($invalid->body(), true, 512, JSON_THROW_ON_ERROR);
    expectHistory($invalid->statusCode() === 400, $message);
    expectHistory(($invalidBody['error']['code'] ?? null) === 'invalid_query_parameters', 'Erro de query deve usar envelope padronizado.');
}
expectHistory($repository->calls === $beforeInvalid, 'Consultas inválidas não podem acessar o repository.');
$tests += count($invalidQueries);

$patientTooLong = str_repeat('p', 129);
$tooLong = $application->handle(new Request(
    'GET',
    '/api/v1/telemetry?patient_id=' . $patientTooLong . '&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z'
));
expectHistory($tooLong->statusCode() === 400, 'patient_id acima de 128 caracteres deve ser rejeitado.');
$tests++;


$validQuery = '/api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z';
$unavailableApplication = new Application(
    telemetryRepository: new HistoryUnavailableRepository(),
    alertAccessContext: new HistoryTestAccessContext()
);
$unavailableResponse = $unavailableApplication->handle(new Request('GET', $validQuery));
$unavailableBody = json_decode($unavailableResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectHistory($unavailableResponse->statusCode() === 503, 'Banco indisponível deve retornar HTTP 503.');
expectHistory(($unavailableBody['error']['code'] ?? null) === 'persistence_unavailable', 'Erro de conexão deve usar código seguro.');
$tests++;

$failedApplication = new Application(
    telemetryRepository: new HistoryFailedRepository(),
    alertAccessContext: new HistoryTestAccessContext()
);
$failedResponse = $failedApplication->handle(new Request('GET', $validQuery));
$failedBody = json_decode($failedResponse->body(), true, 512, JSON_THROW_ON_ERROR);
expectHistory($failedResponse->statusCode() === 500, 'Falha de consulta deve retornar HTTP 500.');
expectHistory(($failedBody['error']['code'] ?? null) === 'history_query_failed', 'Falha de consulta deve usar código padronizado.');
$tests++;

echo 'OK: ' . $tests . " cenários da consulta paginada do histórico.\n";
