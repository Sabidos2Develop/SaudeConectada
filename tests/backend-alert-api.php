<?php

declare(strict_types=1);

use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Persistence\Alerts\AlertRepositoryInterface;
use SaudeConectada\Backend\Persistence\Alerts\AlertTransitionException;

require dirname(__DIR__) . '/backend/vendor/autoload.php';

function alertApiExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class FakeAlertAccessContext implements AlertAccessContextInterface
{
    public function __construct(private ?string $actor, private bool $allowed = true)
    {
    }
    public function authenticatedActorId(): ?string { return $this->actor; }
    public function canAccessPatient(string $patientId): bool { return $this->allowed && $patientId === 'patient-demo'; }
    public function canReviewAlerts(string $patientId): bool { return $this->allowed && $patientId === 'patient-demo'; }
}

final class FakeAlertRepository implements AlertRepositoryInterface
{
    public int $listCalls = 0;
    public int $detailCalls = 0;
    public int $reviewCalls = 0;
    public ?string $reviewActor = null;
    public bool $forceTransitionFailure = false;

    public function listAlerts(array $filters, int $limit, int $offset): array
    {
        $this->listCalls++;
        return [
            'records' => [[
                'alert_id' => '9007199254740993',
                'schema_version' => '1.0',
                'source' => 'deterministic_rule_engine',
                'patient_id' => 'patient-demo',
                'device_id' => 'smartband-synthetic',
                'category' => 'measurement_condition',
                'priority' => 'review',
                'status' => 'awaiting_human_review',
                'summary' => 'Alerta sintético',
                'created_at' => '2026-11-29T12:00:00.000000Z',
                'updated_at' => '2026-11-29T12:00:00.000000Z',
            ]],
            'total' => 1,
        ];
    }

    public function findAlertDetail(string $alertId): ?array
    {
        $this->detailCalls++;
        if ($alertId !== '9007199254740993') {
            return null;
        }
        return [
            'alert_id' => $alertId,
            'patient_id' => 'patient-demo',
            'status' => 'awaiting_human_review',
            'evidence' => [['telemetry_record_id' => '44']],
            'history' => [['event_type' => 'created', 'actor_type' => 'system']],
        ];
    }

    public function reviewAlert(string $alertId, string $targetStatus, string $actorId, string $justification, ?string $notes): array
    {
        $this->reviewCalls++;
        $this->reviewActor = $actorId;
        if ($this->forceTransitionFailure) {
            throw new AlertTransitionException('Transição inválida.');
        }
        return [
            'alert_id' => $alertId,
            'patient_id' => 'patient-demo',
            'status' => $targetStatus,
            'history' => [[
                'event_type' => 'status_changed',
                'actor_type' => 'user',
                'actor_id' => $actorId,
                'justification' => $justification,
            ]],
        ];
    }
}

$repo = new FakeAlertRepository();
$context = new FakeAlertAccessContext('user-reviewer-01');
$app = new Application(
    alertAccessContext: $context,
    alertRepositoryFactory: static fn (): AlertRepositoryInterface => $repo
);
$tests = 0;

$list = $app->handle(new Request(
    'GET',
    '/api/v1/alerts?patient_id=patient-demo&from=2026-11-28T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&page=1&per_page=20'
));
$listBody = json_decode($list->body(), true, 512, JSON_THROW_ON_ERROR);
alertApiExpect($list->statusCode() === 200, 'Listagem autorizada deve retornar HTTP 200.');
alertApiExpect($listBody['data'][0]['alert_id'] === '9007199254740993', 'ID BIGINT deve ser serializado como string.');
alertApiExpect($listBody['pagination']['total'] === 1, 'Listagem deve incluir paginação.');
alertApiExpect($repo->listCalls === 1, 'Listagem válida deve chamar repository uma vez.');
$tests++;

$invalidList = $app->handle(new Request(
    'GET',
    '/api/v1/alerts?patient_id=patient-demo&from=2026-11-28T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&per_page=101'
));
alertApiExpect($invalidList->statusCode() === 400, 'per_page acima de 100 deve ser rejeitado.');
alertApiExpect($repo->listCalls === 1, 'Query inválida não pode acessar repository.');
$tests++;

$validOffsetDate = $app->handle(new Request(
    'GET',
    '/api/v1/alerts?patient_id=patient-demo&from=2026-11-28T03%3A00%3A00.123456-03%3A00&to=2026-11-30T03%3A00%3A00.654321-03%3A00'
));
alertApiExpect($validOffsetDate->statusCode() === 200, 'ISO 8601 válido com offset e microssegundos deve ser aceito.');
$tests++;

$repositoryCallsBeforeInvalidDates = $repo->listCalls;
foreach ([
    '2026-02-30T00:00:00Z',
    '2026-04-31T00:00:00Z',
    '2026-12-01T24:00:00Z',
    '2026-12-01T12:60:00Z',
    '2026-12-01T12:00:60Z',
    '2026-12-01T12:00:00+15:00',
    '2026-12-01T12:00:00+14:30',
] as $invalidDate) {
    $invalidDateResponse = $app->handle(new Request(
        'GET',
        '/api/v1/alerts?patient_id=patient-demo&from=' . rawurlencode($invalidDate) . '&to=2026-12-02T00%3A00%3A00Z'
    ));
    alertApiExpect($invalidDateResponse->statusCode() === 400, 'Data ISO inválida deve ser recusada: ' . $invalidDate);
}
alertApiExpect($repo->listCalls === $repositoryCallsBeforeInvalidDates, 'Datas inválidas não podem executar consultas ao repositório.');
$tests++;

foreach (['', '%20', '%20%20%20'] as $encodedPatient) {
    $invalidPatient = $app->handle(new Request(
        'GET',
        '/api/v1/alerts?patient_id=' . $encodedPatient . '&from=2026-11-28T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z'
    ));
    alertApiExpect($invalidPatient->statusCode() === 400, 'patient_id vazio ou em branco deve ser recusado.');
}
alertApiExpect($repo->listCalls === $repositoryCallsBeforeInvalidDates, 'patient_id inválido não pode executar consultas ao repositório.');
$tests++;

$anonymous = new Application(
    alertRepositoryFactory: static fn (): AlertRepositoryInterface => $repo
);
$anonymousList = $anonymous->handle(new Request(
    'GET',
    '/api/v1/alerts?patient_id=patient-demo&from=2026-11-28T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z'
));
alertApiExpect($anonymousList->statusCode() === 401, 'A API deve negar listagem sem contexto autenticado.');
$tests++;

$wrongScope = new Application(
    alertAccessContext: new FakeAlertAccessContext('user-other', false),
    alertRepositoryFactory: static fn (): AlertRepositoryInterface => $repo
);
$scopeResponse = $wrongScope->handle(new Request(
    'GET',
    '/api/v1/alerts?patient_id=patient-demo&from=2026-11-28T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z'
));
alertApiExpect($scopeResponse->statusCode() === 403, 'A listagem deve negar escopo de paciente não autorizado.');
$tests++;

$detail = $app->handle(new Request('GET', '/api/v1/alerts/detail?alert_id=9007199254740993'));
$detailBody = json_decode($detail->body(), true, 512, JSON_THROW_ON_ERROR);
alertApiExpect($detail->statusCode() === 200, 'Detalhe autorizado deve retornar HTTP 200.');
alertApiExpect($detailBody['data']['evidence'][0]['telemetry_record_id'] === '44', 'Detalhe deve expor evidências vinculadas.');
$tests++;

$reviewBody = json_encode([
    'alert_id' => '9007199254740993',
    'target_status' => 'acknowledged',
    'justification' => 'Recebido para avaliação humana.',
    'notes' => 'Registro sintético.',
], JSON_THROW_ON_ERROR);
$review = $app->handle(new Request(
    'POST',
    '/api/v1/alerts/review',
    $reviewBody,
    ['Content-Type' => 'application/json', 'Accept' => 'application/json']
));
$reviewResult = json_decode($review->body(), true, 512, JSON_THROW_ON_ERROR);
alertApiExpect($review->statusCode() === 200, 'Revisão com identidade autenticada deve retornar HTTP 200.');
alertApiExpect($repo->reviewActor === 'user-reviewer-01', 'Ator deve vir do contexto autenticado, não do cliente.');
alertApiExpect($reviewResult['data']['history'][0]['actor_id'] === 'user-reviewer-01', 'Trilha de auditoria deve identificar o ator autenticado.');
$tests++;

$readOnlyContext = new class implements AlertAccessContextInterface {
    public function authenticatedActorId(): ?string { return 'user-read-only'; }
    public function canAccessPatient(string $patientId): bool { return $patientId === 'patient-demo'; }
    public function canReviewAlerts(string $patientId): bool { return false; }
};
$readOnlyApp = new Application(
    alertAccessContext: $readOnlyContext,
    alertRepositoryFactory: static fn (): AlertRepositoryInterface => $repo
);
$readOnlyReview = $readOnlyApp->handle(new Request(
    'POST',
    '/api/v1/alerts/review',
    json_encode([
        'alert_id' => '9007199254740993',
        'target_status' => 'acknowledged',
        'justification' => 'Tentativa de revisão sem permissão.',
    ], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
alertApiExpect($readOnlyReview->statusCode() === 403, 'Usuário com leitura, mas sem permissão de revisão, deve receber HTTP 403.');
$tests++;

$forgedActor = $app->handle(new Request(
    'POST',
    '/api/v1/alerts/review',
    json_encode([
        'alert_id' => '9007199254740993',
        'target_status' => 'acknowledged',
        'justification' => 'Tentativa inválida.',
        'actor_id' => 'attacker',
    ], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
alertApiExpect($forgedActor->statusCode() === 400, 'actor_id enviado pelo cliente deve ser recusado.');
$tests++;

$repo->forceTransitionFailure = true;
$conflict = $app->handle(new Request(
    'POST',
    '/api/v1/alerts/review',
    json_encode([
        'alert_id' => '9007199254740993',
        'target_status' => 'resolved',
        'justification' => 'Tentativa de salto de estado.',
    ], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
alertApiExpect($conflict->statusCode() === 409, 'Transição inválida deve retornar HTTP 409.');
$tests++;

$preflight = $app->handle(new Request('OPTIONS', '/api/v1/alerts', '', [
    'Origin' => 'http://127.0.0.1:5500',
    'Access-Control-Request-Method' => 'GET',
    'Access-Control-Request-Headers' => 'accept',
]));
alertApiExpect($preflight->statusCode() === 204, 'CORS preflight GET para alertas deve ser aceito na origem local aprovada.');
$tests++;

echo 'OK: ' . $tests . " grupos de cenários da API de alertas e revisão humana.\n";
